Espo.define('mcp:views/modals/secret', ['views/modal', 'mcp:views/util'], function (Dep, Util) {
    return Dep.extend({
        backdrop: 'static',

        _template: '<div class="mcp-secret"></div>',

        setup: function () {
            this.header = this.translate('New client secret', 'labels', 'McpClient');
            this.buttonList = [{name: 'close', label: 'Close'}];
        },

        afterRender: function () {
            this.$el.find('.mcp-secret').html(
                '<p>' + Util.esc(this.translate('secretShownOnce', 'labels', 'McpClient')) + '</p>'
                + '<p>Client ID<br><code>' + Util.esc(this.options.clientId) + '</code></p>'
                + '<p>Client secret<br><code style="word-break:break-all">' + Util.esc(this.options.secret) + '</code></p>'
            );
        }
    });
});
