Espo.define('mcp:controllers/mcp', 'controller', function (Dep) {
    return Dep.extend({
        defaultAction: 'connections',

        /** #Mcp: kept for old links; connections now live on the user's profile. */
        connections: function () {
            this.getRouter().navigate('#UserProfile', {trigger: true, replace: true});
        },

        /** #Mcp/consent/r=...: approve an app sign-in started at /api/mcp/authorize. */
        consent: function (options) {
            this.main('mcp:views/consent', {request: (options || {}).r || ''});
        }
    });
});
