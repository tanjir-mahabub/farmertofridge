// Plugin
ArticleEditor.add('plugin', 'section', {
    start: function() {
        this.app.toolbar.add('sectionbutton', {
            title: 'section',
            icon: '<i class="fa fa-file-alt"></i>',
            command: 'section.toggle'
        });
    },
    toggle: function(args) {
        console.log("hello article");
    }
});