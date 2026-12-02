Espo.define('mcp:views/mcp-client/detail', 'views/detail', function (Dep) {
    return Dep.extend({
        setup: function () {
            Dep.prototype.setup.call(this);
            this.addMenuItem('buttons', {
                action: 'newSecret',
                label: this.translate('New client secret', 'labels', 'McpClient'),
                style: 'default'
            }, true);
        },

        actionNewSecret: function () {
            this.confirm(this.translate('newSecretConfirm', 'labels', 'McpClient'), () => {
                Espo.Ajax.postRequest('mcp/clients/' + encodeURIComponent(this.model.id) + '/secret', {}).done(data => {
                    this.model.fetch();
                    this.createView('secret', 'mcp:views/modals/secret', {clientId: data.clientId, secret: data.clientSecret}, view => view.render());
                });
            });
        }
    });
});
