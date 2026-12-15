import {
	btn,
	browser,
	Button,
	CardContainer,
	cards,
	checkbox,
	collapsebtn,
	column,
	comp,
	Component,
	ComponentState,
	DataSourceStore,
	datasourcestore,
	DatePicker,
	datepicker,
	DateTime,
	Format,
	FunctionUtil,
	h3,
	hr,
	selectallcheckboxfield,
	list,
	menu,
	menucolumn,
	router,
	splitter,
	table,
	tbar,
} from "@intermesh/goui";
import {MonthView} from "./MonthView.js";
import {WeekView} from "./WeekView.js";
import {adapter, CalendarEvent, calendarStore, categoryStore, t, ValidTimeSpan, viewStore} from "./Index.js";
import {YearView} from "./YearView.js";
import {SplitView} from "./SplitView.js";
import {client, filterpanel, JmapDataSource, jmapds, modules, principalDS, RecurrenceField, userDS} from "@intermesh/groupoffice-core";
import {CalendarView} from "./CalendarView.js";
import {CategoryWindow} from "./CategoryWindow.js";
import {ResourcesWindow} from "./ResourcesWindow.js";
import {CalendarAdapter} from "./CalendarAdapter.js";
import {ListView} from "./ListView.js";
import {CalendarItem} from "./CalendarItem.js";
import {CalendarList} from "./CalendarList.js";
import {CategoryList} from "./CategoryList.js";
import {ProviderList} from "./ProviderList.js";
import {ViewWindow} from "./ViewWindow";

export class Main extends Component {

	// id = 'calendar'
	// title = t('Calendar')
	// cls = 'hbox'
	west: Component
	cards: CardContainer
	cardMenu: Component
	currentText: Component

	date: DateTime

	timeSpan!: ValidTimeSpan
	printCurrentBtn: Button

	inboxBtn: Button

	picker: DatePicker
	spanAmount?: number = 31 // 2-7, 14, 21, 28

	//eventStore: DataSourceStore<JmapDataSource<CalendarEvent>>
	declare adapter

	private calendarList: CalendarList
	private categoryList: CategoryList

	/** Set once the inCalendars filter is applied. Events are not loaded before, to avoid flashing all calendars. */
	private calendarsApplied = false
	private categoryLoad: Promise<void> = Promise.resolve()

	/** The view that is currently shown. While set, the calendar list is disabled */
	private activeView?: any
	/** The route (e.g. 'month' or 'days-5') that was shown before the view was entered */
	private routeBeforeView?: string
	private viewBar!: Component

	constructor() {
		super();
		this.cls = 'hbox fit tablet-cards';

		this.stateId = "calendar-main";

		this.registerProviders(adapter);
		this.adapter = adapter;

		this.adapter.onLoad = () => {
			this.view.update();
		};

		const inviteStore = datasourcestore({
			dataSource: jmapds('CalendarEvent'),
			filters: {'invites': {inbox:true}},
			sort: [{property: 'start'}]
		});

		const weekView= new WeekView(this.adapter),
			monthView = new MonthView(this.adapter),
			yearView = new YearView(this.adapter),
			splitView = new SplitView(this.adapter),
			listView = new ListView(this.adapter);

		monthView.on('selectweek', ( {day}) => {
			this.routeTo('week', day);
		});
		monthView.on('dayclick', ({day}) => {
			this.routeTo('day', day);
		});
		yearView.on('dayclick', ({day}) => {
			this.routeTo('day', day);
		})
		yearView.on('weekclick', ({week}) => {
			this.routeTo('week', week);
		});
		yearView.on('monthclick', ({month}) => {
			this.routeTo('month', month);
		});
		const rights = modules.get("community", "calendar")!.userRights;

		const providerList = new ProviderList(this.adapter).on('change', () => this.updateView());
		this.categoryList = new CategoryList().on('change', ({ids}) => {
			this.adapter.byType('event').store.setFilter('inCategories', ids.length ? {inCategories: ids} : undefined);
			this.updateView();
		});
		// remembers if the user collapsed the categories
		this.categoryList.stateId = "calendar-categories";

		this.items.add(
			this.west = comp({tagName: 'aside', width: 274, cls:'scroll', style: {paddingTop:'1.2rem', minWidth: '27.4rem'}},
				tbar({cls: "for-medium-device"},
					'->',
					btn({
						title: t("Close"),
						icon: "close",
						handler: () => {
							this.west.el.cls('-active');
						}
					})
				),
				this.picker = datepicker({
					cls:'not-medium-device',
					showWeekNbs: false,// client.user.calendarPreferences.showWeekNumbers,
					enableRangeSelect: true,
					listeners: {
						'select': ({date}) => {
							this.date = date!;
							const span = this.timeSpan += (this.timeSpan.endsWith('s') ? '-'+this.spanAmount : '');
							this.routeTo(span, this.date);
						},
						'select-range': ( {start, end}) => {
							const days = Math.round((end!.clone().setHours(12).getTime() - start!.clone().setHours(12).getTime()) / 8.64e7) + 1;
							this.date = start!;
							if (days < 8) {
								let span = this.timeSpan == 'split' ? 'split' : 'days';
								this.routeTo(span+'-'+days, this.date);
							} else {

								this.routeTo('weeks-'+days, this.date);
								//this.setSpan('weeks', days);
							}

						}
					}
				}),
				comp({cls:'scroll'},
					this.renderViews(),
					this.calendarList = new CalendarList(),
					tbar({cls: "compact table-aligned"},
						selectallcheckboxfield({list: providerList.list}),
						comp({tagName: 'h4', text: t('Other')})
					),
					providerList,
					tbar({cls: "compact table-aligned"},
						selectallcheckboxfield({list: this.categoryList.list}),
						comp({tagName: 'h4', text: t('Categories','core','core')}),
						"->",

						btn({
							icon: "add",
							hidden: !rights.mayChangeCategories,
							title: t('Create category'), handler: () => {
								const dlg = new CategoryWindow();
								dlg.show();
								dlg.form.create({});
							}
						}),
						collapsebtn({
							target: this.categoryList
						})

					),
					this.categoryList,
					filterpanel({
						entityName: "CalendarEvent",
						store: this.adapter!.byType('event').store
					}).on('filterchange', (f) => {  })
				)
			),
			splitter({
				stateId: "calendar-splitter-west",
				resizeComponent: this.west
			}),
			comp({cls: 'vbox active', flex: 1},
				tbar({},
					btn({
						cls: "not-medium-device",
						listeners: {
							render: ({target}) => {
								target.icon = this.west.hidden ? "left_panel_open" : "left_panel_close";
							}
						},
						icon: "left_panel_close",
							handler: btn => {
							const h = this.west.hidden;
							this.west.hidden = !h;
							btn.icon = h ? 'left_panel_close' : 'left_panel_open';
							this.saveState();
						}
					}),
					btn({cls: "for-medium-device", icon: "menu", handler: _ => {
						this.west.el.cls('!active');
					}}),
					btn({
						cls: 'not-medium-device',
						icon: 'add',
						title: t('New event'),
						handler: _ => (new CalendarItem({key:'',data:{
							start:(new DateTime).format('Y-m-d\TH:00:00.000'),
							title: t('New event'),
							showWithoutTime: client.user.calendarPreferences?.defaultDuration == null,
							duration: client.user.calendarPreferences?.defaultDuration ?? "P1D",
							calendarId: CalendarView.selectedCalendarId
						}})).save()
					}),
					this.inboxBtn = btn({
						cls:'not-medium-device accent filled',
						icon: 'inbox',
						title: t('Invitations'),
						menu: menu({}, list({
							store:inviteStore,
							renderer: (r, row) => {
								const item = new CalendarItem({key:r.id + "", data:r}),
									owner = item.owner,
									press = function(b:Button,s:'accepted'|'tentative'|'declined') {
										b.el.cls('+pressed');
										b.disabled;
										item.updateParticipation(s,() => {
											inviteStore.reload();
										});

									};
								return [
									comp({cls:'pad'},
										comp({html:'<i style="color:#'+item.color.htmlEncode()+'">&bull;</i> <strong>'+r.title.htmlEncode()+'</strong><br><small>'+(owner?.name ?? owner?.email ?? t('Unknown owner')).htmlEncode()+'</small>' }),
										h3({text: item.compactDate}),
										comp({tagName: 'small', hidden: !item.isRecurring, text: item.isRecurring ? RecurrenceField.toText(r.recurrenceRule, item.start) : ''}),
									comp({cls:'group'},
										btn({itemId: 'accepted', text:t('Accept'), handler:b=>press(b,'accepted')}),
										btn({itemId: 'tentative', text:t('Maybe'), handler:b=>press(b,'tentative')}),
										btn({itemId: 'declined', text:t('Decline'), handler:b=>press(b,'declined')})
									),
									),

									hr()
								];
							}
						}))

					}),
					this.currentText = comp({cls: "cal period-title", tagName: 'h3', text: t('Today')}),
					//'->',
					this.cardMenu = comp({cls: 'group not-medium-device', flex:'0 0 auto'},
						btn({icon: 'view_day', text: t('Day'), handler: _b => this.routeTo('day', this.date)}),
						btn({icon: 'view_week', text: t('5 Days'), handler: _b => this.routeTo('days-5', this.date)}),
						btn({icon: 'view_week', text: t('Week'), handler: _b => this.routeTo('week', this.date)}),
						btn({icon: 'view_module', text: t('Month'), handler: _b => this.routeTo('month', this.date)}),
						btn({icon: 'view_compact', text: t('Year'), handler: _b => this.routeTo('year', this.date)}),
						btn({icon: 'call_split', text: t('Split'), handler: _b => this.routeTo('split-5', this.date)}),
						btn({icon: 'list', text: t('List'), handler: _b => this.routeTo('list', this.date)}),
					),
					btn({icon:'view_agenda',cls: 'for-medium-device', flex:'0 0 auto', menu:menu({},
						btn({icon: 'view_day', text: t('Day'), handler: _b => this.routeTo('day', this.date)}),
						btn({icon: 'view_week', text: t('5 days'), handler: _b => this.routeTo('days-5', this.date)}),
						btn({icon: 'view_week', text: t('Week'), handler: _b => this.routeTo('week', this.date)}),
						btn({icon: 'view_module', text: t('Month'), handler: _b => this.routeTo('month', this.date)}),
						btn({icon: 'view_compact', text: t('Year'), handler: _b => this.routeTo('year', this.date)}),
						btn({icon: 'call_split', text: t('Split'), handler: _b => this.routeTo('split-5', this.date)}),
						btn({icon: 'list', text: t('List'), handler: _b => this.routeTo('list', this.date)}),
					)}),
					comp({cls: 'group', flex: '1 1 50%', style:{justifyContent: 'end'}},
						btn({icon: 'keyboard_arrow_left', title: t('Previous'), allowFastClick:true, handler: b => this.backward()}),
						btn({
							icon: "today",
							title: t('Today'),
							handler: _b => {
								this.goto().updateView()
							}
						}),
						btn({icon: 'keyboard_arrow_right', title: t('Next'), allowFastClick:true, handler: b => this.forward()}),
					),
					btn({icon:'more_vert',cls: 'not-small-device', menu:menu({},
						btn({
							icon: 'print', text:t('Print'), menu: menu({},
								this.printCurrentBtn = btn({icon: 'print', text: t('Current view'), handler:() => {
									let view = this.timeSpan;
									//if(['day', 'week', 'month', 'list'].includes(view)) {
										this.openPDF(view);
									// } else {
									// 	this.openPDF(view);
									// }
								}}),
								//'-',
								btn({icon: 'view_list', text: t('List'), handler:() => { this.openPDF('list'); }}),
								btn({icon: 'view_day', text: t('Day'), handler:() => { this.openPDF('day'); }}),
								btn({icon: 'view_week', text: t('Workweek'), handler:() => { this.openPDF('days', 5); }}),
								btn({icon: 'view_week', text: t('Week'), handler:() => { this.openPDF('week'); }}),
								btn({icon: 'view_module', text: t('Month'), handler:() => { this.openPDF('month'); }})
							)
						}),

						btn({
							icon:'meeting_room',
							//hidden: !rights.mayChangeResources,
							text:t('Resources')+'…',
							handler: _ => { (new ResourcesWindow()).show()}
						}),

						checkbox({
							name:'showDeclined',
							label: t('Show declined events'),
							listeners: {
								change: async ({newValue}) => {
									await userDS.update(client.user.id, {"calendarPreferences/showDeclined": newValue});
									this.updateView();
								}
							}
						}),
					)})
				),
				this.cards = cards({flex: 1, activeItem:1, listeners: {render: ({target}) => this.applySwipeEvents(target)}},
					weekView,
					monthView,
					yearView,
					splitView,
					listView
				)
			)
		);

		CalendarItem.showCategoryColor = !!client.user.calendarPreferences?.showCategoryColor;
		const onUserChange = async ({target, changes}: any) => {
			if(!changes.updated || changes.updated.indexOf(client.user.id) === -1) {
				return;
			}
			// read the value from the fetched user, client.user might not be updated yet
			const user = await target.single(client.user.id),
				showCategoryColor = !!user?.calendarPreferences?.showCategoryColor;
			if(showCategoryColor !== CalendarItem.showCategoryColor) {
				CalendarItem.showCategoryColor = showCategoryColor;
				if(this.calendarsApplied) {
					this.view.update();
				}
			}
		};
		userDS.on('change', onUserChange);
		this.on('remove', () => userDS.un('change', onUserChange));

		this.date = new DateTime();
		// NOPE:router will call setSpan and render
		// calendar store load will call first view update
		this.calendarList.on('changevisible', ({ids}) => {
			// A view has its own set of calendars. Ignore the calendar list until the view is left.
			if(this.activeView) {
				return;
			}
			this.applyCalendars(ids);
		});
		this.on('render', () => {
			this.cards.cls = client.user.calendarPreferences.multiLine ? 'multiline':'';
			if(Main.isPhone()) {
				this.setSpan(Main.phoneSpan(), 0);
			} else if(client.user.calendarPreferences?.startView) {
				const parts = client.user.calendarPreferences?.startView.split('-');
				this.setSpan(parts[0], parseInt(parts[1] ?? 0));
			} else {
				this.setSpan('month', 0);
			}

			inviteStore.load();
		});

		// on a phone, switch between the day (portrait) and week (landscape) view when the device is rotated
		const portrait = window.matchMedia("(orientation: portrait)"),
			onOrientationChange = () => {
				// offsetParent is null while the calendar is hidden, like when another module is open
				if(Main.isPhone() && this.el.offsetParent) {
					this.routeTo(Main.phoneSpan(), this.date);
				}
			};
		portrait.addEventListener("change", onOrientationChange);
		this.on('remove', () => portrait.removeEventListener("change", onOrientationChange));
	}

	/**
	 * True on a phone, in portrait and in landscape. browser.isSmallDevice() only checks the width, which a phone
	 * in landscape exceeds, so in landscape the height is checked. The touch screen check keeps a low desktop
	 * browser window out.
	 */
	private static isPhone(): boolean {
		if(browser.isSmallDevice()) {
			return true;
		}
		const media = browser.smallDeviceMedia().replace("max-width", "max-height");
		return browser.hasTouchScreen() && window.matchMedia(`(orientation: landscape) and ${media}`).matches;
	}

	/**
	 * The default time span on a phone: the day view in portrait and the week view in landscape
	 */
	private static phoneSpan(): ValidTimeSpan {
		return window.matchMedia("(orientation: portrait)").matches ? 'day' : 'week';
	}

	private applySwipeEvents(cards: CardContainer) {
		let initX = 0, initY = 0;
		cards.el.on('touchstart', e => {
			initX = e.changedTouches[0].screenX;
			initY = e.changedTouches[0].screenY;
		}).on('touchend', e => {
			const diffX = initX - e.changedTouches[0].screenX,
				diffY = initY - e.changedTouches[0].screenY;
			if(Math.abs(diffY) > Math.abs(diffX) || Math.abs(diffX) < 10) return;
			if (diffX > 0) {
				this.forward();
			} else {
				this.backward();
			}
		})
	}


	private applyCalendars(ids: string[]) {
		this.calendarsApplied = true;
		CalendarItem.visibleCalendarCount = ids.length;
		this.applyInCalendarFilter(ids);
		this.updateView();

		// isVisible is saved to the server with a delay, so pass the visible calendars explicitly
		// instead of letting the server use the stored (stale) isVisible values.
		categoryStore.setFilter('inCalendars', {operator: "OR", conditions: [{inCalendars: ids}, {mine: true}]});
		// Never run two loads at once. A slow, older response could otherwise replace the newer filtered one.
		this.categoryLoad = this.categoryLoad.catch(() => {}).then(() => categoryStore.load()).then(() => {
			if(CalendarItem.showCategoryColor) {
				// items resolve their category when rendered. Render again so the category color is applied.
				this.view.update();
			}
		});
	}

	private enterView(view: any) {
		// when switching from one view to another, keep the route from before the first view
		if(!this.activeView) {
			this.routeBeforeView = this.spanRoute();
		}
		this.activeView = view;
		this.calendarList.disabled = true;
		this.viewBar.items.get(0)!.text = view.name;
		this.viewBar.hidden = false;

		// A view may contain calendars that are not in the calendar list. isVisible is left untouched.
		this.applyCalendars(view.calendarIds ?? []);

		if(view.defaultView) {
			this.routeTo(view.defaultView, this.date);
		}
	}

	private leaveView() {
		if(!this.activeView) {
			return;
		}
		this.activeView = undefined;
		this.calendarList.disabled = false;
		this.viewBar.hidden = true;

		this.applyCalendars(this.calendarList.visibleIds());

		if(this.routeBeforeView && this.routeBeforeView !== this.spanRoute()) {
			this.routeTo(this.routeBeforeView, this.date);
		}
		this.routeBeforeView = undefined;
	}

	/**
	 * The current time span as used in the route. Spans with a variable length have their amount appended.
	 */
	private spanRoute() {
		const fixed = ['day', 'week', 'month', 'list', 'year'];
		return fixed.includes(this.timeSpan) ? this.timeSpan : this.timeSpan + '-' + this.spanAmount;
	}

	private applyInCalendarFilter(calendarIds: string[]) {
		const store = this.adapter.byType('event').store;

		//const calendarIds = Object.keys(this.inCalendars).filter(key => this.inCalendars[key])
		store.setFilter('inCalendars', {
			inCalendars: calendarIds
		});

	}

	/**
	 * Opens the PDF print of the calendar
	 *
	 * @param type The view to print (day, days, week, weeks, month, list)
	 * @param amount The number of days for the "days" and "weeks" views. Defaults to the amount of the current view.
	 */
	private openPDF(type:string, amount?: number) {

		let start = this.picker.value;
		amount = amount ?? this.spanAmount ?? 7;

			if(type == "list") {

			let end = start.clone();

			switch (this.timeSpan) {

				case 'days':
				case 'weeks':
					end.addDays(this.spanAmount!);
					break;

				case 'split':
					end.addDays(this.spanAmount!);
					break;
				/** @fallthough */
				case 'week':
					end.addDays(7);
					break;
				case 'month':
				case 'list':
					start.setDate(1);
					end.setDate(1).addMonths(1).addDays(-1);
					break;
				case 'year':
					start.setDate(1);
					start.setMonth(1);
					end = start.clone().addYears(1).addDays(-1);
					break;
			}

			window.open(client.pageUrl('community/calendar/printList/' + start.format('Y-m-d') + "/" + end.format('Y-m-d')));
		} else if(['day', 'month', 'list'].includes(type)) {
			window.open(client.pageUrl('community/calendar/print/' + type + '/'+ this.date.format('Y-m-d')));
		} else if(['week', 'days'].includes(type) && client.user.calendarPreferences?.printWeekInGrid) {
			start.setDay(DateTime.firstWeekDay);
			window.open(client.pageUrl('community/calendar/print/' + type + '/' + start.format('Y-m-d')));
		} else if(type ==='week') {
			start.setDay(DateTime.firstWeekDay);
			window.open(client.pageUrl('community/calendar/printRange/week/7/' + start.format('Y-m-d')));
		} else {
			if(type === 'days' && amount === 5) {
				start.setWeekDay(0); // workweek starts on the first day of the week
			}
			window.open(client.pageUrl('community/calendar/printRange/' + type + '/' + amount + '/' + start.format('Y-m-d')));
		}
	}

	private get view() : CalendarView {
		return this.cards.items.get(this.cards.activeItem) as CalendarView;
	}

	private renderViews() {

		const viewsTable = table({
			store: viewStore,
			emptyStateHtml:'',
			headers:false,
			rowSelectionConfig: {
				multiSelect: false,
				listeners: {
					'selectionchange': ({selected}) => {
						if(selected[0]) {
							this.enterView(selected[0].record);
						}
					}
				}
			},
			listeners: {
				'render': ({target}) => {
					void target.store.load();
				},
			},
			columns:[
				column({
					id: "icon",
					width: 40,
					renderer: (value, record) => comp({tagName: "i", cls: "icon", text:'group'})
				}),
				column({id:'name'}),
				menucolumn({
					menu: menu({
							listeners: {
								show: ({target}) => {
									const record = viewStore.get(target.dataSet.rowIndex)!;
									target.findChild("edit")!.disabled = !record.myRights.mayAdmin;
									target.findChild("delete")!.disabled = !record.myRights.mayAdmin;
								}
							}
						},
						btn({itemId: "edit", icon: 'edit', text: t('Edit'), handler: async (me) => {
							const record = viewStore.get(me.parent!.dataSet.rowIndex)!;
							const dlg = new ViewWindow();
							await dlg.load(record.id);
							dlg.show();
						}}),
						btn({itemId: "delete", icon: 'delete', text: t('Delete'), handler: (me) => {
							const record = viewStore.get(me.parent!.dataSet.rowIndex)!;
							void viewStore.dataSource.confirmDestroy([record.id]);
						}})
					)
				})]
		});

		this.viewBar = tbar({cls: 'compact table-aligned', hidden: true},
			comp({tagName: 'h4'}),
			'->',
			btn({icon: 'close', text: t('Close views'), handler: () => {
				viewsTable.rowSelection?.clear();
				this.leaveView();
			}})
		);

		return comp({}, this.viewBar, viewsTable);
	}

	protected buildState(): ComponentState {
		const s = super.buildState();

		s.westHidden = this.west.hidden;
		return s;
	}

	protected restoreState(state: ComponentState) {
		super.restoreState(state);

		this.west.hidden = state.westHidden;
	}

	routeTo(view:string, date: DateTime) {
		router.goto("calendar/" + view + "/" + date.format('Y-m-d'));
	}

	goto(date = new DateTime()): this {
		this.date = date;
		return this;
	}

	backward() {
		this.forward(-1);
	}

	forward(value = 1) {
		let route = this.timeSpan;
		switch (this.timeSpan) {
			case "day":
				this.date.addDays(value);
				break;
			case 'days':
			case 'weeks':
				route += '-'+this.spanAmount;
				if(this.spanAmount === 5) // workweek
					this.date.addDays(value * 7);
				else
					this.date.addDays(value * this.spanAmount!);
				break;
			case 'split':
				route += '-'+this.spanAmount;
				/** @fallthough */
			case 'week':
				this.date.addDays(value * 7);
				break;
			case 'month':
			case 'list':
				this.date.addMonths(value);
				break;
			case 'year':
				this.date.addYears(value);
				break;
			default:
				this.date.addDays(value * this.spanAmount!);
				route += '-'+this.spanAmount;
		}

		router.goto("calendar/"+route+"/"+this.date.format('Y-m-d'));
	}


	/**
	 * Sets the time span that the calendar displays and refreshes the view.
	 *
	 * @param value The type of time span to display (e.g. day, week, month)
	 * @param amount The number of days the span covers, used for variable length spans (e.g. 2-7, 14, 21, 28)
	 */
	setSpan(value: ValidTimeSpan, amount: number) {
		this.timeSpan = value;
		this.spanAmount = amount;
		this.updateView();
	}

	updateView(buffered?:boolean) {
		const tabs = ({
			// timeSpan : [cardIndex, cardnameIndex]
			'day': [0, 0],
			'days': [0, -1],
			'week': [0, 2],
			'weeks': [1, -1],
			'month': [1, 3],
			'year': [2, 4],
			'split': [3,5],
			'list': [4,6],
			'custom': [5,-1]
		})[this.timeSpan];

		this.cardMenu.items.forEach(i => i.el.cls('-active'));
		this.cards.activeItem = tabs[0];
		if (tabs[1] !== -1) {
			this.cardMenu.items.get(tabs[1])!.el.cls('+active');
		}
		const start = this.date.clone();
		let end;
		switch (this.timeSpan) {
			case 'year':
				this.spanAmount = undefined;
				this.currentText.text = start.format('Y');
				break;
			case 'month':
			case 'list':
				this.spanAmount = undefined;
				this.currentText.html = start.format('F ') + `<em> ${start.format('Y')}</em>`;
				break;
			case 'week':
				this.spanAmount = 7;
				/** @fall-though intended */
			case 'split':
				start.setWeekDay(0);
				this.currentText.html = start.format('F ') + `<em> ${start.format('Y')}</em>`;
				break
			case 'weeks':
				start.setWeekDay(0);
				this.spanAmount = Math.ceil(this.spanAmount! / 7) * 7;
				end = start.clone().addDays(this.spanAmount - 1);
				this.currentText.text = 'W' + start.format('W') + ' - W' + end.format('W');
				break;
			case 'days':
				if(this.spanAmount === 5) {
					this.cardMenu.items.get(1)!.el.cls('+active');
					start.setWeekDay(0); // workweek. start monday
				}
				end = start.clone().addDays(this.spanAmount! - 1);
				this.currentText.text = start.format('j M') + ' - ' + end.format('j M');
				break;
			case 'day':
				this.spanAmount = 1;
				this.currentText.text = this.date.format('j F');
				break;
		}
		this.picker.setValue(start, end);

		if(!this.calendarsApplied) {
			// applyCalendars() calls updateView() again when the calendar list has loaded
			return;
		}

		if(buffered) {
			// for the fast previous/forward clickers
			this.bufferedUpdate(start);
		} else {
			this.view.goto(start, this.spanAmount!);
		}
	}

	private bufferedUpdate = FunctionUtil.buffer(200, (start: DateTime)=> {
		this.view.goto(start, this.spanAmount!);
	})

	private registerProviders(adapter: CalendarAdapter){

		const onChange = (v: boolean, key: string) => {
			this.adapter.byType(key).enabled = v;
			jmapds('User').update(client.user.id, {calendarPreferences: {[key+'sAreVisible']: v}});
		};

		adapter.registerProvider('event', {
			enabled: true,
			watch:true,
			store:datasourcestore({
			dataSource:jmapds('CalendarEvent'),
			relations: {
				modifier: {dataSource: principalDS, path: "modifiedBy"},
				creator: {dataSource: principalDS, path:'createdBy'}
			}}),
			*items(start:DateTime,end:DateTime) {
				// Sort personal calendar events on top so merged events will favor the personal one over shared items.
				const pId = client.user.calendarPreferences?.personalCalendarId;
				const events = (this.store as DataSourceStore<JmapDataSource<CalendarEvent>>).data
					.sort((a,b) => (b.calendarId === pId ? 1 : 0) - (a.calendarId === pId ? 1 : 0));

				for (const e of events) {
					for(const item of CalendarItem.expand(e as CalendarEvent, start, end)) {
						if ((!item.isDeclined || client.user.calendarPreferences.showDeclined!==false) ) {
							yield item;
						}
					}
				}
			},
			load(start:DateTime,end:DateTime) {
				this.store!.setFilter('period', {
					after: start.format('Y-m-d'),
					before: end.format('Y-m-d')
				});

				return this.store!.load();
			}
		});

		adapter.registerProvider('holiday', {
			enabled: client.user.calendarPreferences?.holidaysAreVisible,
			checkbox: {color:'#025d7b', label: t('Holidays'), onChange},
			list:[],
			open(){},
			load(start:DateTime,end:DateTime) {
				if(!client.user.holidayset) {
					client.user.holidayset = client.user.language;
				}
				return client.jmap("core/Holiday/fetch",{
					holidaySet: client.user.holidayset, lang: client.user.holidayset.replace("_", "-"),from:start.format('Y-m-d'),till:end.format('Y-m-d')
				}).then(r => {
					this.list = r.list;
				});
			},
			*items(start: DateTime, end: DateTime) {
				for(const o of this.list) {
					const start = DateTime.createFromFormat(o.start,'Y-m-d')!;

					let title  = o.title;
					if(o.region) {
						title += " (" + o.region + ")";
					}
					yield new CalendarItem({
						key: '',
						start,
						extraIcons: ['family_star'],
						defaultColor: '025d7b',
						data: {
							title: title,
							duration: o.duration,
							showWithoutTime: true,
						},
						cal: {
							name: t("Holidays")
						}
					});
				}
			}
		});

		if(modules.isAvailable("community", "tasks"))
		adapter.registerProvider('task', {
			enabled: client.user.calendarPreferences?.tasksAreVisible,
			checkbox: {color:'#7e472a', label: t('Tasks', 'community', 'tasks'), onChange},
			store: datasourcestore({
				dataSource: jmapds('Task'),
				relations: {
					modifier: {dataSource: principalDS, path: "modifiedBy"},
					creator: {dataSource: principalDS, path:'createdBy'}
				}
			}),
			*items(from:DateTime,until:DateTime) {
				for(const task of this.store!.items) {
					let date;

					if(task.progress == 'completed') {
						date = task.progressUpdated || (new DateTime()).format('Y-m-d'); // slice date
					} else {
						date = task.due || task.start || (new DateTime()).format('Y-m-d');
					}

//if(task.title =='test taak met bogus timezone') debugger;
					const start = DateTime.createFromFormat(date.substring(0,10), 'Y-m-d');

					if(!start) {
						continue;
					}

					if(start.date <= until.date && start.date >= from.date) {
						// console.log(task.progress, date, start, task.title, task);
						task.duration = 'PT1H';
						task.showWithoutTime = true;
						yield new CalendarItem({
							key: '-',
							start,
							open() {
								const dlg = new go.modules.community.tasks.TaskDialog();
								dlg.show();
								dlg.load(task.id);
							},
							extraIcons: [task.progress == 'completed' ? 'task_alt' : 'radio_button_unchecked'],
							defaultColor: '7e472a',
							data: task,
							cal: {
								name: t("Tasks")
							}
						});
					}
				}
			},
			load(start:DateTime,end:DateTime) {
				// this.store!.setFilter("todo", {
				// 	start: start.format('Y-m-d')+'..'+end.format('Y-m-d'),
				// }).setFilter('done', {
				// 	progressUpdated: start.format('Y-m-d')+'..'+end.format('Y-m-d'),
				// 	//progress: 'NOT needs-action OR in-progress'
				// });
				this.store.setFilter('range',{
					operator: "OR",
					conditions: [
						{start:null,due:null},
						{start: start.format('Y-m-d')+'..'+end.format('Y-m-d')},
						{due: start.format('Y-m-d')+'..'+end.format('Y-m-d')},
						{progressUpdated: start.format('Y-m-d')+'..'+end.format('Y-m-d')}
					]
				});
				this.store.setFilter('showInCalendar' , {showInCalendar: true})
				return this.store!.load();
			}
		});

		if(modules.isAvailable("community", "addressbook") && modules.get("community", "calendar")?.settings?.enableBirthdayCalendar !== false)
		adapter.registerProvider('birthday', {
			enabled: client.user.calendarPreferences?.birthdaysAreVisible,
			checkbox: {color:'#009c63', label: t('Birthdays'), onChange},
			store: datasourcestore({
				dataSource: jmapds('Contact'),
				relations: {
					modifier: {dataSource: principalDS, path: "modifiedBy"},
					creator: {dataSource: principalDS, path:'createdBy'}
				}
			}),
			*items(from:DateTime,end:DateTime) {
				const sy= from.getYear(),
					ey= end.getYear();
				for(const b of this.store.items) {
					const start = DateTime.createFromFormat(b.birthday,'Y-m-d')!;
					const born = start.getYear();
					start.setYear(b.birthday.split('-')[1]<7?ey:sy);
					const age = start.getYear()- born;
					yield new CalendarItem({
						key: "",
						start,
						open() {
							const dlg = new go.modules.community.addressbook.ContactDialog();
							dlg.show();
							dlg.load(b.id);
						},
						extraIcons: ['cake'],
						defaultColor: '009c63',
						data:{
							title: t('{name}\'s birthday').replace('{name}',b.name)+ ' ('+age+')',
							duration: 'P1D',
							showWithoutTime:true,
						},
						cal: {
							name: t("Birthdays")
						}
					});
				}
			},
			load(start:DateTime,end:DateTime) {
				start = start.clone().addDays(1);// birthday filter end date in inclusive
				this.store! //.setFilter('addressBookIds', {addressBookIds: go.User.birthdayPortletAddressBooks})
					.setFilter('isOrganisation', {isOrganization: false})
					.setFilter('birthday', {birthday: start.format('Y-m-d')+'..'+end.format('Y-m-d')})
				return this.store!.load();
			}
		});
	}
}