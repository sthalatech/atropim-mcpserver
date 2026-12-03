Espo.define('mcp:views/connections', ['view', 'mcp:views/util'], function (Dep, Util) {
    return Dep.extend({
        _template: '<div style="max-width:960px;margin:24px auto;padding:0 16px"><div class="panel panel-default"><div class="panel-body mcp-connections" style="padding:24px"></div></div></div>',

        events: {
            'click [data-action="revoke"]': function (e) { this.revoke($(e.currentTarget).data('id'), $(e.currentTarget).data('name')); },
            'click [data-action="create"]': function () { this.create(); },
            'click [data-action="copy"]': function (e) {
                const text = $(e.currentTarget).data('text');
                navigator.clipboard && navigator.clipboard.writeText(text);
                Espo.Ui.success('Copied');
            }
        },

        setup: function () {
            if (this.options.embedded) {
                this._template = '<div class="mcp-connections"></div>';
            }
            this.data = null;
            this.newToken = null;
            this.wait(true);
            this.load().always(() => this.wait(false));
        },

        load: function () {
            return Espo.Ajax.getRequest('mcp/connections').done(data => { this.data = data; });
        },

        reload: function () {
            this.load().done(() => this.reRender());
        },

        fmt: function (value) {
            return value ? this.getDateTime().toDisplay(value) : '';
        },

        afterRender: function () {
            const d = this.data, esc = Util.esc;
            if (!d) {
                this.$el.find('.mcp-connections').html('<p>MCP connections could not be loaded.</p>');
                return;
            }
            let html = (this.options.embedded ? '' : '<h3>MCP connections</h3>')
                + '<p>AI apps you connected to AtroPIM, and personal tokens for apps that cannot sign in themselves. '
                + 'Every app works with your permissions, limited to the scopes you granted it.</p>'
                + '<p>MCP server address: <code>' + esc(d.endpoint) + '</code> '
                + '<a href="javascript:" data-action="copy" data-text="' + esc(d.endpoint) + '">copy</a></p>';

            if (this.newToken) {
                html += '<div class="alert alert-success"><b>Token created.</b> Copy it now; it will not be shown again.<br>'
                    + '<code style="word-break:break-all">' + esc(this.newToken) + '</code> '
                    + '<a href="javascript:" data-action="copy" data-text="' + esc(this.newToken) + '">copy</a><br>'
                    + '<span class="text-muted">Send it as <code>Authorization: Bearer &lt;token&gt;</code> to the address above.</span></div>';
            }

            html += '<table class="table table-striped" style="margin-top:16px"><thead><tr>'
                + '<th>Name</th><th>Type</th><th>Scopes</th><th>Expires</th><th>Last used</th><th></th></tr></thead><tbody>';
            if (!d.list.length) {
                html += '<tr><td colspan="6" class="text-muted">Nothing connected yet.</td></tr>';
            }
            d.list.forEach(c => {
                const type = c.type === 'personal' ? 'Personal token' + (c.tokenHint ? ' …' + esc(c.tokenHint) : '') : 'App sign-in';
                html += '<tr' + (c.expired ? ' class="text-muted"' : '') + '><td>' + esc(c.name) + '</td><td>' + type + '</td>'
                    + '<td>' + c.scopes.map(esc).join(', ') + '</td>'
                    + '<td>' + (c.expired ? 'Expired' : (c.expiresAt ? esc(this.fmt(c.expiresAt)) : 'Never')) + '</td>'
                    + '<td>' + esc(this.fmt(c.lastUsedAt)) + '</td>'
                    + '<td class="text-right"><button class="btn btn-default btn-sm" data-action="revoke" data-id="' + esc(c.id)
                    + '" data-name="' + esc(c.name) + '">' + (c.type === 'personal' ? 'Delete' : 'Disconnect') + '</button></td></tr>';
            });
            html += '</tbody></table>';

            html += '<h4 style="margin-top:32px">New personal token</h4>'
                + '<p class="text-muted">For MCP clients that cannot sign in with OAuth. Prefer connecting the app itself where it offers sign-in.</p>'
                + '<div class="form-group" style="max-width:420px"><label>Name</label>'
                + '<input type="text" class="form-control" name="tokenName" placeholder="e.g. Cursor on my laptop" maxlength="100"></div>'
                + '<label>Scopes</label>' + Util.scopeCheckboxes(this, d.grantable, ['catalog-read'])
                + '<div class="form-group" style="margin-top:12px"><label>Valid for</label>' + Util.daySelect(d.maxDays) + '</div>'
                + '<button class="btn btn-primary" data-action="create">Create token</button>';

            this.$el.find('.mcp-connections').html(html);
        },

        create: function () {
            const name = this.$el.find('input[name="tokenName"]').val().trim();
            if (!name) {
                Espo.Ui.error('Give the token a name.');
                return;
            }
            Espo.Ajax.postRequest('mcp/connections', {
                name: name,
                scopes: Util.checkedScopes(this.$el),
                days: parseInt(this.$el.find('select[name="days"]').val(), 10)
            }).done(data => {
                this.newToken = data.token;
                this.reload();
            });
        },

        revoke: function (id, name) {
            this.confirm({message: 'Disconnect "' + name + '"? The app loses access immediately.', confirmText: 'Disconnect'}, () => {
                Espo.Ajax.request('mcp/connections/' + encodeURIComponent(id), 'DELETE').done(() => {
                    Espo.Ui.success('Disconnected');
                    this.newToken = null;
                    this.reload();
                });
            });
        },

        updatePageTitle: function () {
            if (!this.options.embedded) {
                this.setPageTitle('MCP connections');
            }
        }
    });
});
