#!/usr/bin/env bash
set -euo pipefail

# Invoked as the same unprivileged user as the native installer, only in omp-ci.
php <<'PHP'
<?php
require 'tools/bootstrap.php';
if (getenv('OMI_NATIVE_INSTALL_TEST') !== '1'
    || realpath('.') !== getenv('OMI_NATIVE_TEST_APP')
    || \PKP\config\Config::getVar('database', 'name') !== 'omp-ci'
    || !function_exists('posix_geteuid') || posix_geteuid() === 0) {
    throw new RuntimeException('HTTP fixture requires the disposable non-root omp-ci application');
}
new \PKP\cliTool\CommandLineTool(['omi-http-portability-fixture']);
$contextId = \Illuminate\Support\Facades\DB::table('presses')->where('path', 'omi-settings-fixture')->value('press_id');
if (!$contextId) throw new RuntimeException('Native settings fixture press is missing');
$plugin = new \APP\plugins\generic\studioIntegration\StudioIntegrationPlugin();
$plugin->updateSetting((int)$contextId, 'enabled', true, 'bool');
PHP

fixture="$(mktemp -d)"
server_pid=''
cleanup() {
  if [[ -n "$server_pid" ]]; then kill "$server_pid" 2>/dev/null || true; wait "$server_pid" 2>/dev/null || true; fi
  if [[ -f "$fixture/config.inc.php" ]]; then cp "$fixture/config.inc.php" config.inc.php; fi
  rm -rf "$fixture"
}
trap cleanup EXIT
cp config.inc.php "$fixture/config.inc.php"
python3 <<'PY'
import pathlib, re
config = pathlib.Path('config.inc.php')
text, count = re.subn(r'(?m)^allowed_hosts\s*=.*$',
    'allowed_hosts = \'["localhost", "127.0.0.1", "press-a.example.invalid", "press-b.example.invalid"]\'',
    config.read_text())
if count != 1:
    raise RuntimeError('Expected exactly one allowed_hosts setting in the disposable test config')
config.write_text(text)
PY
mkdir -p "$fixture/web/nested"
ln -s "$PWD" "$fixture/web/nested/presses"

for layout in root nested; do
  if [[ "$layout" == root ]]; then
    document_root="$PWD"
    prefix=''
    host='press-a.example.invalid'
  else
    document_root="$fixture/web"
    prefix='/nested/presses'
    host='press-b.example.invalid'
  fi
  # Bind only to loopback. Each job is an isolated runner with no public server.
  php -S 127.0.0.1:18765 -t "$document_root" >"$fixture/server.log" 2>&1 &
  server_pid=$!
  if ! python3 - "$prefix" "$host" <<'PY'
import base64, hashlib, hmac, json, pathlib, sys, time, urllib.error, urllib.request, xml.etree.ElementTree as ET
prefix, host = sys.argv[1:]
plugin = pathlib.Path('plugins/generic/studioIntegration')
expected_version = ET.parse(plugin / 'version.xml').findtext('release').removesuffix('.0')
def get(path, headers=None):
    request = urllib.request.Request('http://127.0.0.1:18765' + prefix + path, headers={'Host': host, **(headers or {})})
    return urllib.request.urlopen(request, timeout=15)
for attempt in range(40):
    try:
        with get('/plugins/generic/studioIntegration/version.xml') as response:
            assert response.status == 200
        break
    except urllib.error.URLError:
        if attempt == 39: raise
        time.sleep(0.2)
with get('/index.php/omi-settings-fixture/api/v1/omi-integration') as response:
    assert response.status == 200
    body = json.load(response)
assert body['protocol'] == 'omi-integration/1' and body['profile'] == 'omi-integration/1/omp', body
assert body['implementation']['version'] == expected_version, body
assert body['context']['path'] == 'omi-settings-fixture', body
assert 'launch' in body['capabilities'], body
for asset in ['js/studioIntegration.js', 'css/studioIntegration.css']:
    with get('/plugins/generic/studioIntegration/' + asset) as response:
        assert response.status == 200 and response.read() == (plugin / asset).read_bytes()
try:
    get('/index.php/omi-settings-fixture/api/v1/omi-integration/submission')
except urllib.error.HTTPError as error:
    assert error.code == 401, (error.code, error.read())
else:
    raise AssertionError('Unsigned submission access must remain forbidden')
# Exercise the exact adapter-dependent route behind the operator's original
# class-not-found HTTP 500. A signed nonexistent fixture ID must reach the
# native repository and return 404, without creating or reading a manuscript.
now = int(time.time())
claims = {'protocol': 'omi-integration/1', 'profile': 'omi-integration/1/omp', 'context': {'externalId': body['context']['externalId']},
          'submission': {'externalId': '2147483647'}, 'scope': ['metadata.read'],
          'iat': now, 'exp': now + 300}
encode = lambda value: base64.urlsafe_b64encode(value).rstrip(b'=').decode('ascii')
payload = encode(json.dumps(claims, separators=(',', ':')).encode())
signature = encode(hmac.new(b'ci-only-settings-secret', payload.encode('ascii'), hashlib.sha256).digest())
try:
    get('/index.php/omi-settings-fixture/api/v1/omi-integration/submission',
        {'Authorization': 'OMI ' + payload + '.' + signature})
except urllib.error.HTTPError as error:
    detail = json.load(error)
    assert error.code == 404 and detail['error']['code'] == 'submission_not_found', (error.code, detail)
else:
    raise AssertionError('Nonexistent signed fixture submission must return native 404')
with get('/index.php/omi-settings-fixture/api/v1/omi-integration/platform-capabilities') as response:
    platform = json.load(response)
    assert response.status == 200 and platform['profile'] == 'omi-integration/1/omp', platform
# Change permissions only within the disposable plugin fixture.
adapter = plugin / 'classes/Adapters/Omp35Adapter.php'
original_mode = adapter.stat().st_mode & 0o777
try:
    adapter.chmod(0)
    for route in ['', '/platform-capabilities', '/submission']:
        try:
            get('/index.php/omi-settings-fixture/api/v1/omi-integration' + route)
        except urllib.error.HTTPError as error:
            detail = json.load(error)
            assert error.code == 503 and detail['error']['code'] == 'PLUGIN_INSTALLATION_INCOMPLETE', (error.code, detail)
        else:
            raise AssertionError('Incomplete native install was not blocked: ' + route)
finally:
    adapter.chmod(original_mode)
with get('/index.php/omi-settings-fixture/api/v1/omi-integration') as response:
    assert response.status == 200
print('Native OMP HTTP routes, assets, authorization and unreadable-file recovery passed: ' + host + prefix)
PY
  then
    tail -n 70 "$fixture/server.log"
    exit 1
  fi
  kill "$server_pid"
  wait "$server_pid" 2>/dev/null || true
  server_pid=''
done
