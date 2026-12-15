/**
 * Copyright Intermesh
 *
 * This file is part of Group-Office. You should have received a copy of the
 * Group-Office license along with Group-Office. See the file /LICENSE.TXT
 *
 * If you have questions write an e-mail to info@intermesh.nl
 *
 * @version $Id: ContextMenu.js 22112 2018-01-12 07:59:41Z mschering $
 * @copyright Copyright Intermesh
 * @author Merijn Schering <mschering@intermesh.nl>
 */

/**
 * go.Modules.isAvailable() reads the module list of the GOUI core, which the editor page doesn't load. Its "Save as"
 * dialog has none of the dialogs of other modules either, so it shows no menu items for them.
 */
var documentServerIsModuleAvailable = function (package, name) {
    return !!window.groupofficeCore && go.Modules.isAvailable(package, name);
};

GO.files.FilesContextMenu = function(config)
{
    if(!config)
    {
        config = {};
    }
    config['shadow']='frame';
    config['minWidth']=180;

    this.downloadButton = new Ext.menu.Item({
        iconCls: 'ic-file-download',
        text: t("Download"),
        handler: function(){
            go.util.downloadFile(GO.url("files/file/download",{id:this.records[0].data.id,inline:"0"}));
        },
        scope: this
    });

    this.saveAsPdf = new Ext.menu.Item({
        iconCls: 'ic-compare-arrows',
        text: t("Save as PDF"),
        handler: function () {

            GO.request({
                maskEl: Ext.getBody(),
                url: 'files/file/convert',
                params: {
                    id: this.records[0].data.id,
                    format: 'pdf',
                },
                success: function (action, response, result) {
                    var filesModule = GO.mainLayout.getModulePanel('files');
                    if (filesModule && filesModule.gridStore){
                        filesModule.gridStore.reload();
                    }
                }
            });
        },
        scope: this
    });

    this.downloadAsPdf = new Ext.menu.Item({
        iconCls: 'ic-file-download',
        text: t("Download as PDF"),
        handler: function () {
            go.util.downloadFile(GO.url("files/file/convertAndDownload", {id: this.records[0].data.id, format: 'pdf'}));
        },
        scope: this
    });



    /*this.pasteButton = new Ext.menu.Item({
                    iconCls: 'btn-paste',
                    text: 'Paste',
                    cls: 'x-btn-text-icon',
                    handler: function(){
                        this.fireEvent('paste', this);
                    },
                    scope: this
                });*/

    this.deleteButton = new Ext.menu.Item({
        iconCls: 'ic-delete',
        text: t("Delete"),
        handler: function(){
            this.fireEvent('delete', this, this.records, this.clickedAt);
        },
        scope: this
    });

    this.cutButton= new Ext.menu.Item({
        iconCls: 'ic-content-cut',
        text: t("Cut"),
        handler: function(){
            this.fireEvent('cut', this, this.records, this.clickedAt);
        },
        scope: this
    });
    this.copyButton = new Ext.menu.Item({
        iconCls: 'ic-content-copy',
        text: t("Copy"),
        handler: function(){
            this.fireEvent('copy', this, this.records, this.clickedAt);
        },
        scope: this
    });

    this.bookmarkButton = new Ext.menu.Item({
        iconCls: 'ic-favorite',
        text: t("Add to favorites", "files"),
        scope:this,
        handler: function(){
            GO.request({
                url:'files/bookmark/submit',
                params:{
                    folder_id: this.records[0].data.id
                },
                success:function(action, response, result){
                    this.fireEvent('addBookmark',this,this.records[0].data.id);
                },
                scope:this
            })
        }
    })


    this.compressButton = new Ext.menu.Item({
        iconCls: 'ic-archive',
        text: t("Compress"),
        handler: function(){
            this.fireEvent('compress', this, this.records, this.clickedAt);
        },
        scope: this
    });
    this.decompressButton = new Ext.menu.Item({
        iconCls: 'ic-unarchive',
        text: t("Decompress"),
        handler: function(){
            this.fireEvent('decompress', this, this.records, this.clickedAt);
        },
        scope: this
    });

    config['items'] = [this.downloadButton];

    if (documentServerIsModuleAvailable("business", "fileconverter")) {
        config['items'].push('-');
        config['items'].push(this.saveAsPdf);
        config['items'].push(this.downloadAsPdf);
        config['items'].push('-');
    }

    config['items'].push(this.bookmarkButton);

    config['items'].push(this.cutSeparator = new Ext.menu.Separator());
    config['items'].push(this.cutButton);
    config['items'].push(this.copyButton);
    //this.pasteButton,
    config['items'].push(this.deleteSeparator = new Ext.menu.Separator());
    config['items'].push(this.deleteButton);
    config['items'].push(this.compressSeparator = new Ext.menu.Separator());
    config['items'].push(this.compressButton);
    config['items'].push(this.decompressButton);

    this.createDownloadLinkButton = new Ext.menu.Item({
        iconCls: 'ic-link',
        text: t("Create download link", "files"),
        handler: function(){
            this.fireEvent('download_link', this, this.records, this.clickedAt, false);
        },
        scope: this
    });
    config['items'].push(this.createDownloadLinkButton);

    if(documentServerIsModuleAvailable("legacy", "email")) {
        this.downloadLinkButton = new Ext.menu.Item({
            iconCls: 'ic-email',
            text: t("Email download link", "files"),
            handler: function(){
                this.fireEvent('download_link', this, this.records, this.clickedAt, true);
            },
            scope: this
        });
        config['items'].push(this.downloadLinkButton);

        this.emailFilesButton = new Ext.menu.Item({
            iconCls: 'ic-email',
            text: t("Email files", "email"),
            handler: function(){
                this.fireEvent('email_files', this, this.records);
            },
            scope: this
        });
        config['items'].push(this.emailFilesButton);
    }

    // Download selected (As Zip)
    this.downloadSelectedFilesButton = new Ext.menu.Item({
        iconCls: 'ic-cloud-download',
        text: t("Download selected", "files"),
        handler: function(){
            this.fireEvent('download_selected', this, this.records, this.clickedAt);
        },
        scope: this
    });
    config['items'].push(this.downloadSelectedFilesButton);


    GO.files.FilesContextMenu.superclass.constructor.call(this, config);

    this.addEvents({

        'paste' : true,
        'cut' : true,
        'copy' : true,
        'delete' : true,
        'compress' : true,
        'decompress' : true,
        'download_link' : true,
        'email_files' : true,
        'addBookmark' : true,
        'download_selected': true

    });

}

Ext.extend(GO.files.FilesContextMenu, Ext.menu.Menu,{
    /*tree or grid */

    clickedAt : 'grid',

    records : [],

    showAt : function(xy, records, clickedAt, forFileSearchModule)
    {
        this.records = records;
        forFileSearchModule = forFileSearchModule || false;

        if(forFileSearchModule){
            this.decompressButton.setVisible(!forFileSearchModule);
            this.cutSeparator.setVisible(!forFileSearchModule);
            this.cutButton.setVisible(!forFileSearchModule);
            this.copyButton.setVisible(!forFileSearchModule);
            this.downloadSelectedFilesButton.setVisible(!forFileSearchModule);
            this.compressButton.setVisible(!forFileSearchModule);
            if (documentServerIsModuleAvailable("business", "fileconverter")) {
                this.downloadAsPdf.setVisible(!forFileSearchModule);
                this.saveAsPdf.setVisible(!forFileSearchModule);
            }

        } else {

            if(clickedAt)
                this.clickedAt = clickedAt;

            var extension = '';

            if(records.length=='1')
            {
                extension = records[0].data.extension;

                switch (extension) {
                    case 'doc':
                    case 'docx':
                    case 'txt':
                    case 'xls':
                    case 'xlsx':
                    case 'ppt':
                    case 'pptx':
                    case 'ods':
                    case 'odt':
                    case 'odp':
                        if (documentServerIsModuleAvailable("business", "fileconverter")) {
                            this.saveAsPdf.show();
                            this.downloadAsPdf.show();
                        }
                        break;
                    default:
                        this.saveAsPdf.hide();
                        this.downloadAsPdf.hide();
                }

                switch(extension)
                {
                    case 'zip':
                    case 'tar':
                    case 'tgz':
                    case 'gz':
                        this.downloadButton.show();

                        this.decompressButton.show();
                        this.compressButton.hide();
                        if(this.downloadLinkButton)
                            this.downloadLinkButton.show();
                        this.createDownloadLinkButton.show();

                        if(this.emailFilesButton)
                            this.emailFilesButton.show();

                        this.bookmarkButton.hide();

                        break;

                    //				case '':
                    //
                    //					this.downloadButton.show();
                    //
                    //					this.decompressButton.show();
                    //					this.compressButton.hide();
                    //					if(this.downloadLinkButton)
                    //						this.downloadLinkButton.show();
                    //					this.createDownloadLinkButton.show();
                    //
                    //					if(this.emailFilesButton)
                    //						this.emailFilesButton.show();
                    //
                    //
                    //					this.bookmarkButton.hide();
                    //
                    //					break;
                    case 'folder':

                        this.downloadButton.hide();

                        this.decompressButton.hide();
                        clickedAt == 'tree' || records[0].store.reader.jsonData['permission_level']<GO.permissionLevels['create'] ? this.compressButton.hide() : this.compressButton.show();

                        if(this.downloadLinkButton)
                            this.downloadLinkButton.hide();

                        this.createDownloadLinkButton.hide();

                        if(this.emailFilesButton)
                            this.emailFilesButton.hide();

                        this.bookmarkButton.show();

                        break;

                    default:

                        this.downloadButton.show();

                        clickedAt == 'tree' ? this.compressButton.hide() : this.compressButton.show();
                        this.decompressButton.hide();

                        if(this.downloadLinkButton)
                            this.downloadLinkButton.show();

                        this.createDownloadLinkButton.show();

                        if(this.emailFilesButton)
                            this.emailFilesButton.show();

                        this.bookmarkButton.hide();

                        break;
                }
            }else
            {

                clickedAt == 'tree' ? this.compressButton.hide() : this.compressButton.show();
                this.decompressButton.hide();
                this.downloadButton.hide();

                this.saveAsPdf.hide();
                this.downloadAsPdf.hide();

                this.createDownloadLinkButton.hide();

                if(this.emailFilesButton)
                    this.emailFilesButton.show();

                Ext.each(this.records, function(record) {
                    if (record.data.extension == 'folder') {

                        if(this.emailFilesButton)
                            this.emailFilesButton.hide();

                        return false;
                    }
                }, this);

            }

        }

        GO.files.FilesContextMenu.superclass.showAt.call(this, xy);
    }
});
