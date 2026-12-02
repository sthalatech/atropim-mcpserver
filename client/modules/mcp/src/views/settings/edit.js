Espo.define('mcp:views/settings/edit', 'views/settings/edit', function (Dep) {
    return Dep.extend({
        scope: 'Settings',

        recordView: 'mcp:views/admin/settings',

        getBreadcrumbsItems() {
            return [
                this.getAdminBreadcrumbsItem(),
                {label: this.getLanguage().translate('mcpSettings', 'labels', 'Admin')}
            ];
        }
    });
});
