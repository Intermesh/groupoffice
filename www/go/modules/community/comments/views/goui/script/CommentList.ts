import {
	avatar,
	btn,
	comp,
	Component,
	ComponentEventMap,
	datasourcestore,
	DataSourceStore,
	Format,
	menu,
	Notifier,
	QuoteStripper,
	StoreComponent,
	StoreEventMap,
	t, tbar,
	Window
} from "@intermesh/goui";
import {AclLevel, client, entities, Image, img, principalDS, viewFile} from "@intermesh/groupoffice-core";
import {CommentDialog} from "./CommentDialog.js";
import {formatCommentDay} from "./Format.js";
import {commentDS, commentLabelDS} from "./Index.js";
import {fixTextContrast} from "./TextContrast.js";


export interface CommentListEventMap extends ComponentEventMap {
	listready: {}
}

class CommentList extends Component<CommentListEventMap> implements StoreComponent {
	public store: DataSourceStore
	public scroller: Component

	public stripQuotes = false;

	constructor() {
		super()

		this.store = datasourcestore({
			dataSource: commentDS,
			sort: [{property: "date", isAscending: true}],
			filters: {
				permissions: {
					permissionLevel: AclLevel.READ
				}
			},
			queryParams: {
				limit: 0
			},
			relations: {
				creator: {
					path: "createdBy",
					dataSource: principalDS
				},
				labelEntities: {
					path: "labels",
					dataSource: commentLabelDS
				}
			}
		});


		this.store.bindComponent(this);

		this.cls = "comments-list";

		this.scroller = comp({
			flex: 1,
			cls: "scroll"
		});

		this.on("render", () => {
			this.scroller.style = {maxHeight: (document.body.offsetHeight * 0.7) + "px"};
		});

		// The comments may have loaded before the list was in the document
		this.on("attach", () => {
			this.fixTextContrast();
		});

		this.items.add(this.scroller);
	}


	public onStoreLoadException(ev: StoreEventMap['loadexception']) {
		void Window.error(ev.reason);
		this.unmask();
	}


	public onBeforeStoreLoad(ev: StoreEventMap['beforeload']) {
		this.mask();
	}

	public onStoreLoad() {
		const imgPromises: Promise<any>[] = [];

		let lastDate: string;

		const records = this.store.all();

		const cmps: Component[] = []

		records.forEach((comment) => {
			let currentDate = formatCommentDay(comment.date);

			if (!lastDate || currentDate !== lastDate) {
				cmps.push(comp({
					tagName: "h5",
					cls: "comment-day",
					text: currentDate
				}))

				lastDate = currentDate;
			}

			if (!comment.creator) {
				comment.creator = {
					name: t("Unknown user")
				};
			}

			const avatarCnt = comp({
					itemId: "avatar-container",
					cls: "comment-avatar",
					listeners: {
						render: ({target}) => {
							target.el.onclick = () => {
								const parts = comment.creator.id.split(":");
								if (parts.length == 1) {
									go.modules.community.addressbook.lookUpUserContact(comment.creator.id)
								} else {
									entities.get("Contact").goto(parts[1]);
								}
							}
						}
					}
				},
				comment.creator.avatarId ?
					img({
						cls: "goui-avatar",
						blobId: comment.creator.avatarId
					}) :
					avatar({
						displayName: comment.creator.name
					})
			);

			let writtenByUser = (client.user.id == comment.creator.id);
			// The writer and admins, and for a draft everyone who may change the item, may edit, delete and send it
			const mayChange = comment.permissionLevel >= AclLevel.DELETE;



			let body: string, quote: string = "";
			if (this.stripQuotes) {
				const qs = new QuoteStripper(comment.text);

				quote = qs.getQuote();

				body = qs.getBodyWithoutQuote();
			} else {
				body = comment.text;
			}

			const commentComp = comp({
				flex: 1,
				cls: "comment-comment normalize" + (comment.section === "draft" ? " draft" : ""),
				style: {
					backgroundColor: writtenByUser ? "var(--fg-main-tp)" : "var(--bg-mid)"
				},
				html: body,
				listeners: {
					beforerender: ({target}) => {
						imgPromises.push(Image.replaceImages(target.el));

						// Enlarge images when clicked in window
						Image.enableZoom(target.el);
					},
					render: ({target}) => {

						this.makeLinksExternal(target.el);

						target.el.addEventListener("contextmenu", ev => {
							ev.preventDefault();

							const contextMenu = menu({
									isDropdown: true
								},
								btn({
									icon: "edit",
									text: t("Edit"),
									disabled: !mayChange,
									handler: () => {
										if (mayChange) {
											const commentDlg = new CommentDialog();
											void commentDlg.load(comment.id);
											commentDlg.show();
										}
									}
								}),
								btn({
									icon: "delete",
									text: t("Delete"),
									disabled: !mayChange,
									handler: () => {
										if (mayChange) {
											commentDS.confirmDestroy([comment.id]);
										}
									}
								})
							)

							contextMenu.showAt(ev);
						});
					}
				}
			});


			if (quote) {
				commentComp.items.add(
					btn({
						cls: "outlined",
						text: t("More"),
						handler: (btn) => {
							commentComp.html = comment.text;
							this.makeLinksExternal(commentComp.el);
							fixTextContrast(commentComp.el);
							Image.replaceImages(commentComp.el);
							btn.remove();
						}
					})
				);
			}

			if (comment.section === "private") {
				commentComp.items.add(comp({
					tagName: "i",
					cls: "goui icon comment-mail-status private",
					title: t("Private")
				}));
			} else if (comment.section === "draft") {
				commentComp.items.add(comp({
					tagName: "i",
					cls: "goui icon comment-mail-status draft",
					title: t("Draft")
				}));
			} else if (comment.mailStatus) {
				const mimeTypeCmp = comp({
					tagName: "i",
					cls: "goui icon comment-mail-status "+comment.mailStatus, title: comment.mailStatus
				})
				commentComp.items.add(mimeTypeCmp);
			}

			const labels = comp({
				cls: "hbox"
			});

			comment.labelEntities.forEach((l: any) => {
				labels.items.add(
					comp({
						tagName: "i",
						cls: "icon",
						style: {color: `#${l.color}`, margin: "0"},
						title: l.name,
						html: "label"
					})
				)
			});


			const attachments = comp({
				cls: "vbox comment-attachments"
			});

			comment.attachments.forEach((a: any) => {
				attachments.items.add(
					comp({
							cls: "hbox comment-attachment"
						},
						btn({
							flex: 1,
							icon: "description",
							text: a.name,
							handler: () => {
								viewFile(client.downloadUrl(a.blobId) + "&inline=1", a.name);
							}
						}),
						btn({
							icon: "download",
							handler: () => {
								client.downloadBlobId(a.blobId, a.name).catch((error) => {
									Notifier.error(error)
								});
							}
						})
					)
				);
			});

			commentComp.items.add(labels);
			commentComp.items.add(attachments);

			// The day is in the header above
			commentComp.items.add(comp({tagName: "span", cls: "comment-time", text: Format.time(comment.date)}));

			if (comment.section === "draft") {
				commentComp.items.add(
					tbar({cls: "comment-actions", overflowMenu: true},
						// Posting the draft sends it, like a reply to the customer of a support ticket
						comp({cls: "comment-draft-label", text: t("Draft")}),
						btn({
							icon: "edit",
							text: t("Edit"),
							disabled: !mayChange,
							handler: () => {
								const commentDlg = new CommentDialog();
								void commentDlg.load(comment.id);
								commentDlg.show();
							}
						}),
						btn({
							icon: "delete",
							text: t("Delete"),
							disabled: !mayChange,
							handler: () => {
								commentDS.confirmDestroy([comment.id]);
							}
						}),
						'->',
						btn({
							cls: "filled primary",
							icon: "send",
							text: t("Send"),
							disabled: !mayChange,
							handler: async () => {
								if (await Window.confirm(t("Send this draft?"))) {
									commentDS.update(comment.id, {section: null}).catch((err) => {
										void Window.error(err);
									});
								}
							}
						})
					)
				);
			}

			const triangle = comp({
				cls: writtenByUser ? "comment-triangle comment-triangle-right" : "comment-triangle comment-triangle-left"
			})

			const avatarComp = comp({
					cls: "hbox comment-avatar-column"
				},
				writtenByUser ? triangle : avatarCnt,
				writtenByUser ? avatarCnt : triangle,
			);

			cmps.push(
				comp({
						cls: "hbox",
						style: {
							marginBottom: "0.8rem",
							padding: "0 0.8rem"
						}
					},
					comp({
						cls: ""
					}),
					writtenByUser ? commentComp : avatarComp,
					writtenByUser ? avatarComp : commentComp,
				)
			);
		});

		this.scroller.items.replace(...cmps);
		this.fixTextContrast();

		Promise.all(imgPromises).then(() => {
			this.scroller.el.scrollTop = this.scroller.el.scrollHeight;
			this.unmask();
			this.fire("listready", {});
		});

	}

	/**
	 * Makes the text of mails readable that has a fixed colour, like black on the dark background of the dark theme
	 */
	private fixTextContrast() {
		this.scroller.el.querySelectorAll<HTMLElement>(".comment-comment").forEach(fixTextContrast);
	}

	private makeLinksExternal(el: HTMLElement) {
		const allLinks = el.querySelectorAll('a');

		allLinks.forEach(link => {
			const href = link.getAttribute('href');
			// Skip links without href, mailto:, tel:, etc.
			if (!href || href.startsWith('mailto:') || href.startsWith('tel:')) return;

			link.target = "_blank";
			link.rel = "noopener noreferrer";

		});
	}

	public onRecordRemove(ev: StoreEventMap<any>['remove']) {
	}

	public onRecordAdd(ev: any) {
	}
}

export default CommentList