Espo.define('mcp:views/site/navbar', 'class-replace!mcp:views/site/navbar', function (Dep) {
    return Dep.extend({
        getMenuDataList: function () {
            const list = Dep.prototype.getMenuDataList.call(this);
            const at = list.findIndex(item => item.link === '#UserProfile');
            list.splice(at + 1, 0, {
                link: '#Mcp',
                label: this.getLanguage().translate('MCP connections'),
                icon: '<i class="ph ph-robot"></i>'
            });
            return list;
        }
    });
});
