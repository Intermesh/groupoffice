GO.email.LinkAttachmentDialog = Ext.extend(go.links.CreateLinkWindow,{

	attachmentItem : null, // If this is set to null, then it saves all attachments of the message.
	messagePanel : null,
	attachmentHandle : null,
	attachmentsView : null,
	supportsFiles: true,
	
	constructor : function(config){
		
		config = config || {};
		
		Ext.apply(config, {
			title:t("Search items", "email"),
			singleSelect:true,
		});

		GO.email.LinkAttachmentDialog.superclass.constructor.call(this,config);
	},
	setAttachmentHandle : function(handler) {
		this.attachmentHandle = handler;
	},
	setAttachmentsView : function(attachmentsView) {
		this.attachmentsView = attachmentsView;
	},
	link : function()	{
		const record = this.grid.getSelectionModel().getSelected();
		
		this.getEl().mask();

		if (record.data.entity === "FileNode") {
			go.Db.store("FileNode").single(record.data.entityId).then((node) => {
				if (node["@type"] !== "File") {
					this.useFolder(record, node.id);
				} else {
					this.useFile({
						entity: "File",
						blobId: node.blobId,
						name: node.name,
						size: node.size,
						type: node.mediaType
					});
				}
			}).catch((e) => {
				this.getEl().unmask();
				GO.errorDialog.show(e.description || e.message || e);
			});
			return;
		}

		if(record.data.entity == "Folder") {
			if(this.attachmentHandle) {
				record.data.files_folder_id = record.data.entityId;
				this.attachmentHandle(record.data);
				this.hide();
			} else {
				if (GO.util.empty(this.attachmentItem)) {
					this.saveAllToItem(record, record.data.entityId);
				} else {
					this.saveToItem(record, record.data.entityId);
				}
			}

			return;
		} else if (record.data.entity === 'File') {

				GO.request({
					url: 'files/file/display',
					params: {
						id: record.data.entityId
					},
					success: function (response, options, result) {
						// In order for createButton to work:
						if (!this.entity) {
							this.entity = record.data.entity;
						}
						if (!this.data) {
							this.data = {id: record.data.entityId};
						}


						if(this.attachmentHandle) {
							result.data.entity = "File";
							this.attachmentHandle(result.data);
							this.hide();
						} else {
							GO.email.emailFiles(result.data, this);
						}

					},
					scope: this
				});


			return;
		}

		window.groupofficeCore.files.entityFolder(record.data.entity, record.data.entityId).then((folder) => {
			this.useFolder(record, folder.id);
		}).catch((e) => {
			this.getEl().unmask();
			GO.errorDialog.show(e.description || e.message || e);
		});
	},
	
	/**
	 * Pick files from a folder for the message that the user writes, or save the attachments of a message in it
	 */
	useFolder: function (record, folderId) {
		if (this.attachmentHandle) {
			this.attachmentHandle({files_folder_id: folderId});
			this.hide();
		} else if (GO.util.empty(this.attachmentItem)) {
			this.saveAllToItem(record, folderId);
		} else {
			this.saveToItem(record, folderId);
		}
	},

	/**
	 * Attach the file to the message that the user writes
	 */
	useFile: function (file) {
		if (this.attachmentHandle) {
			this.attachmentHandle(file);
			this.hide();
			return;
		}
		// attachments can't be saved in a file
		this.getEl().unmask();
		GO.errorDialog.show(t("Select a folder please"));
	},

	show : function(attachmentItem,messagePanel){
		this.attachmentItem = attachmentItem;
		this.messagePanel = messagePanel;
		GO.email.LinkAttachmentDialog.superclass.show.call(this);
	},

	saveToItem : function(record,files_folder_id){
		this.getEl().unmask();

		window.groupofficeCore.files.saveAs({
			stateId: 'email-link-attach',
			folderId : files_folder_id,
			name: this.attachmentItem.name
		}, (result) => {
				var dialog = result.dialog, folder_id = result.folderId, filename = result.name;

				GO.request({
					maskEl:dialog.el,
					url: 'email/message/saveAttachment',
					params:{
						uid: this.messagePanel.uid,
						mailbox: this.messagePanel.mailbox,
						number: this.attachmentItem.number,
						encoding: this.attachmentItem.encoding,
						type: this.attachmentItem.type,
						subtype: this.attachmentItem.subtype,
						account_id: this.messagePanel.account_id,
						uuencoded_partnumber: this.attachmentItem.uuencoded_partnumber,
						folder_id: folder_id,
						filename: filename,
						charset:this.attachmentItem.charset,
						sender:this.messagePanel.data.sender,
						tmp_file: this.attachmentItem.tmp_file ? this.attachmentItem.tmp_file : 0,
						filepath:this.messagePanel.data.path//smime message are cached on disk
					},
					success: function(options, response, result)
					{
						
						dialog.hide();
						this.close();
					},
					scope:this
				});
		});
	},
	
	saveAllToItem: function(record,files_folder_id){

		GO.request({
			url: 'email/message/saveAllAttachments',
			params:{
				uid: this.messagePanel.uid,
				mailbox: this.messagePanel.mailbox,
				account_id: this.messagePanel.account_id,
				folder_id: files_folder_id,
				filepath: this.messagePanel.data.path
			},
			success: function(options, response, result){
				// Successfully saved all attachments
				this.getEl().unmask();
				this.close();
			},
			scope:this
		});
	}

});
