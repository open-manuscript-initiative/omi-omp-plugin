<script>
$(function() {
    $('#studioIntegrationSettings').pkpHandler('$.pkp.controllers.form.AjaxFormHandler');
});
</script>
<form class="pkp_form" id="studioIntegrationSettings" method="post" action="{url router=$smarty.const.ROUTE_COMPONENT component="grid.settings.plugins.SettingsPluginGridHandler" op="manage" category="generic" plugin=$pluginName verb="settings" save=true}">
    {csrf}
    {if $installationIncomplete}
        <div class="pkp_notification" role="alert"><p>{$installationErrorMessage|escape}</p><p><code>PLUGIN_INSTALLATION_INCOMPLETE</code></p></div>
    {/if}
    {fbvFormArea id="studioIntegrationSettingsArea"}
        {fbvFormSection title="plugins.generic.studioIntegration.settings.connection"}
            {fbvElement type="text" id="studioUrl" value=$studioUrl label="plugins.generic.studioIntegration.settings.studioUrl" size=$fbvStyles.size.LARGE disabled=$installationIncomplete}
            {fbvElement type="text" id="installationId" value=$installationId label="plugins.generic.studioIntegration.settings.installationId" size=$fbvStyles.size.LARGE disabled=$installationIncomplete}
            {fbvElement type="text" id="sharedSecret" password=true autocomplete="new-password" value="" label="plugins.generic.studioIntegration.settings.sharedSecret" size=$fbvStyles.size.LARGE disabled=$installationIncomplete}
            {fbvElement type="text" id="tokenTtl" value=$tokenTtl label="plugins.generic.studioIntegration.settings.tokenTtl" size=$fbvStyles.size.SMALL disabled=$installationIncomplete}
        {/fbvFormSection}
        {fbvFormSection list=true}
            {fbvElement type="checkbox" id="enableVolumeLauncher" checked=$enableVolumeLauncher label="plugins.generic.studioIntegration.settings.enableVolumeLauncher" disabled=$installationIncomplete}
        {/fbvFormSection}
        {if !$installationIncomplete}
            {fbvFormButtons submitText="common.save" hideCancel=true}
        {/if}
    {/fbvFormArea}
</form>
