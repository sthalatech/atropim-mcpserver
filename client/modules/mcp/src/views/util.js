Espo.define('mcp:views/util', [], function () {
    const esc = function (value) {
        return String(value == null ? '' : value)
            .replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;').replace(/'/g, '&#39;');
    };

    return {
        esc: esc,

        scopeLabel: function (view, scope) {
            return view.getLanguage().translateOption(scope, 'scopes', 'McpConnection');
        },

        /** Lifetime choices up to maxDays (0 = unlimited, which adds "never expires"). */
        dayOptions: function (maxDays) {
            const steps = [1, 7, 30, 90, 180, 365];
            let days = maxDays > 0 ? steps.filter(d => d <= maxDays) : steps.slice();
            if (maxDays > 0 && days.indexOf(maxDays) === -1) {
                days.push(maxDays);
            }
            const out = days.map(d => ({value: d, label: d === 1 ? '1 day' : d + ' days'}));
            if (maxDays === 0) {
                out.push({value: 0, label: 'Never expires'});
            }
            return out;
        },

        defaultDays: function (maxDays) {
            return maxDays === 0 ? 90 : maxDays;
        },

        scopeCheckboxes: function (view, grantable, checked) {
            return grantable.map(function (scope) {
                const fixed = scope === 'catalog-read';
                return '<div class="checkbox" style="margin:6px 0"><label>'
                    + '<input type="checkbox" name="scope" value="' + esc(scope) + '"'
                    + (fixed || checked.indexOf(scope) !== -1 ? ' checked' : '') + (fixed ? ' disabled' : '') + '> '
                    + '<b>' + esc(scope) + '</b> — ' + esc(this.scopeLabel(view, scope)) + '</label></div>';
            }, this).join('');
        },

        daySelect: function (maxDays) {
            const def = this.defaultDays(maxDays);
            return '<select name="days" class="form-control" style="max-width:220px">'
                + this.dayOptions(maxDays).map(o => '<option value="' + o.value + '"' + (o.value === def ? ' selected' : '') + '>'
                    + esc(o.label) + '</option>').join('')
                + '</select>';
        },

        checkedScopes: function ($el) {
            return $el.find('input[name="scope"]:checked').map(function () { return this.value; }).get();
        }
    };
});
