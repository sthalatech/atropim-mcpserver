/** Profile panel: the signed-in user's MCP connections and personal tokens. Only shown on your own profile. */
Espo.define('mcp:views/user-profile/panels/mcp-connections', 'views/record/panels/bottom', function (Dep) {
    return Dep.extend({
        template: null,

        _template: '<div class="mcp-connections-panel" style="padding:12px 20px 20px">{{{list}}}</div>',

        setup: function () {
            Dep.prototype.setup.call(this);
            if (this.model.id !== this.getUser().id) {
                this._template = '<p class="text-muted" style="padding:12px 20px">MCP connections are managed by each user on their own profile. '
                    + 'Administrators see all of them under Administration &rarr; MCP Server &rarr; MCP Connections.</p>';
                return;
            }
            this.createView('list', 'mcp:views/connections', {el: this.options.el + ' .mcp-connections-panel', embedded: true});
        }
    });
});
