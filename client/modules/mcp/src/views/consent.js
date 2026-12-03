Espo.define('mcp:views/consent', ['view', 'mcp:views/util'], function (Dep, Util) {
    return Dep.extend({
        _template: '<div style="max-width:640px;margin:24px auto;padding:0 16px"><div class="panel panel-default"><div class="panel-body mcp-consent" style="padding:24px"></div></div></div>',

        events: {
            'click [data-action="approve"]': function () { this.decide(true); },
            'click [data-action="deny"]': function () { this.decide(false); }
        },

        setup: function () {
            this.info = null;
            this.failure = null;
            this.wait(true);
            Espo.Ajax.getRequest('mcp/consent', {r: this.options.request}, {
                error: xhr => {
                    xhr.errorIsHandled = true;
                    this.failure = xhr.getResponseHeader('X-Status-Reason') || 'This sign-in link is invalid.';
                }
            }).done(data => { this.info = data; }).always(() => this.wait(false));
        },

        afterRender: function () {
            const $c = this.$el.find('.mcp-consent');
            if (!this.info) {
                $c.html('<h3>Cannot connect this app</h3><p>' + Util.esc(this.failure) + '</p>');
                return;
            }
            const i = this.info, name = Util.esc(i.client.name);
            let html = '<h3 style="margin-bottom:16px">Connect ' + name + ' to AtroPIM</h3>';
            if (i.client.isDynamic) {
                html += '<div class="alert alert-warning">This app registered itself; no administrator has checked it. '
                    + 'Only continue if you started connecting it yourself.</div>';
            }
            if (i.client.description && !i.client.isDynamic) {
                html += '<p class="text-muted">' + Util.esc(i.client.description) + '</p>';
            }
            html += '<p>' + name + ' will work in AtroPIM as <b>' + Util.esc(i.userName) + '</b>, '
                + 'limited to what you allow below and to your own permissions. '
                + 'You can disconnect it at any time under <a href="#UserProfile">MCP connections</a> on your profile.</p>'
                + '<h4 style="margin-top:20px">It may</h4>' + Util.scopeCheckboxes(this, i.grantable, i.requested)
                + '<h4 style="margin-top:20px">Keep it connected for</h4>' + Util.daySelect(i.maxDays)
                + '<p class="text-muted" style="margin-top:8px">After that, the app has to be connected again.</p>'
                + '<div style="margin-top:24px">'
                + '<button class="btn btn-primary" data-action="approve">Allow</button> '
                + '<button class="btn btn-default" data-action="deny">Deny</button>'
                + '<span class="text-muted" style="margin-left:12px">You will return to ' + Util.esc(i.client.redirectHost) + '.</span>'
                + '</div>';
            $c.html(html);
        },

        decide: function (approve) {
            this.$el.find('button').prop('disabled', true);
            Espo.Ajax.postRequest('mcp/consent', {
                r: this.options.request,
                approve: approve,
                scopes: Util.checkedScopes(this.$el),
                days: parseInt(this.$el.find('select[name="days"]').val(), 10)
            }).done(data => {
                window.location.href = data.redirect;
            }).fail(() => {
                this.$el.find('button').prop('disabled', false);
            });
        },

        updatePageTitle: function () {
            this.setPageTitle('Connect app');
        }
    });
});
