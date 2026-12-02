Espo.define('mcp:controllers/mcp', 'controller', function (Dep) {
    return Dep.extend({
        defaultAction: 'connections',

        /** #Mcp: the current user's connected apps and personal MCP tokens. */
        connections: function () {
            this.main('mcp:views/connections', {});
        },

        /** #Mcp/consent/r=...: approve an app sign-in started at /api/mcp/authorize. */
        consent: function (options) {
            this.main('mcp:views/consent', {request: (options || {}).r || ''});
        }
    });
});
