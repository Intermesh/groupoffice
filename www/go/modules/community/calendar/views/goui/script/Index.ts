import {client, jmapds, modules, principalDS, router} from "@intermesh/groupoffice-core";
import {Main} from "./Main.js";
import {BaseEntity, datasourcestore, DateTime, E, Format, t as coreT, translate, Window, EntityID} from "@intermesh/goui";
import {CalendarEvent, CalendarItem} from "./CalendarItem.js";
import {EventDetail, EventDetailWindow} from "./EventDetail.js";
import {PreferencesPanel} from "./PreferencesPanel";
import {SystemSettings} from "./SystemSettings.js";
import {EventWindow} from "./EventWindow";
import {CalendarAdapter} from "./CalendarAdapter";

export * from "./Main.js";
export * from "./CalendarList.js";
export * from "./CategoryList.js";
export * from "./ProviderList.js";
export * from "./CalendarView.js";
export * from "./CalendarItem.js";
export * from "./MonthView.js";
export * from "./SplitView.js";
export * from "./WeekView.js";
export * from "./ViewWindow.js";
export * from "./CalendarAdapter.js";
export * from "./OnlineMeetingService.js";

translate.load(GO.lang.core.core, "core", "core");
translate.load(GO.lang.community.calendar, "community", "calendar");

export interface CalendarDefaultAlert {
	/** {offset, relativeTo} | {when} */
	trigger: any
	acknowledged?: string
	action?: 'display' | 'email'
}

export interface Calendar extends BaseEntity {
	/** The user-visible name of the calendar */
	name: string
	description?: string | null
	/** Any valid CSS color value used to display events of this calendar */
	color: string | null
	/** Sort order of calendars in the client UI */
	sortOrder: number
	/** User wishes to see this calendar in their client (per user) */
	isSubscribed: boolean | null
	/** Should the calendar's events be displayed at the moment (per user) */
	isVisible: boolean | null
	/** Should the calendar's events be used for availability calculation (per user) */
	includeInAvailability: 'all' | 'attending' | 'none' | null
	/** Default time zone for events. If null the user's time zone is used */
	timeZone: string | null
	syncToDevice: boolean | null
	/** Use the alerts that the creator of an event set instead of the default alerts (per user) */
	useCreatorAlerts: boolean | null
	defaultAlertsWithTime?: Record<string, CalendarDefaultAlert>
	defaultAlertsWithoutTime?: Record<string, CalendarDefaultAlert>
	/** Calendar owner id. Null for shared calendars and resources */
	ownerId: string | null
	createdBy: string
	webcalUri: string | null
	/** Resource group id. Set when the calendar is a resource */
	groupId: string | null
	publishKey: string | null
	/** Rights of the current user */
	myRights: {
		mayReadFreeBusy: boolean
		mayReadItems: boolean
		mayUpdatePrivate: boolean
		mayRSVP: boolean
		mayWriteOwn: boolean
		mayWriteAll: boolean
		mayAdmin: boolean
		mayDelete: boolean
	}
}

export type ValidTimeSpan = 'day' | 'days' | 'week' | 'weeks' | 'month' | 'year' | 'split' | 'list' | 'custom';
export const calendarStore = datasourcestore({
	dataSource: jmapds<Calendar>('Calendar'),

	filters: {
		default: {
			isSubscribed: true,
			davaccountId : null,
			permissionLevel: 5 // also calendars of which the user may only see the free / busy information
		}
	},
	sort: [{property:'groupId'},{property:'sortOrder'},{property:'name'}],
	relations: {
		owner: {
			path: "ownerId",
			dataSource: principalDS
		},
		group: {
			path: "groupId",
			dataSource:jmapds('ResourceGroup')
		}
	}
});

export const writeableCalendarStore = datasourcestore({
	dataSource:jmapds<Calendar>('Calendar'),
	filters: {
		default: {
			isSubscribed: true,
			davaccountId : null,
			permissionLevel:30/*writeOwn*/
		}
	},
	sort: [{property:'sortOrder'},{property:'name'}],
	relations: {
		owner: {
			path: "ownerId",
			dataSource: principalDS
		}
	}
})

export const categoryStore = datasourcestore({
	dataSource:jmapds('CalendarCategory'),
	sort: [{property:'name'}]
})

export const viewStore = datasourcestore({
	dataSource:jmapds('CalendarView'),
	sort: [{property:'name'}]
})

export const adapter = new CalendarAdapter();

export const t = (key:string,p='community',m='calendar') => coreT(key, p,m);
export const statusIcons = {
	'accepted':		['check_circle', t('Accepted'), 'green'],
	'tentative':	['help', t('Maybe'), 'orange'],
	'declined':		['block', t('Declined'), 'red'],
	'needs-action':['schedule', t('Awaiting reply'), 'orange']
} as {[status:string]: string[]}

/**
 * The text of an event reminder, telling the user when the occurrence already started or ended.
 *
 * Reminders that triggered while the user was logged out are shown at the next login. Without this they look like a
 * reminder for an upcoming event. A reminder that was set to trigger after the start or end, isn't labelled.
 *
 * @param event The event of the reminder
 * @param recurrenceId The occurrence of a recurring event
 * @param triggerAt When the reminder was set to trigger
 * @param date The formatted start date of the occurrence
 */
function remindedEventState(event: CalendarEvent, recurrenceId: string | null | undefined, triggerAt: string, date: string): string {
	const item = new CalendarItem({
		key: event.id + (recurrenceId ? "/" + recurrenceId : ""),
		recurrenceId: recurrenceId ?? undefined,
		override: recurrenceId ? event.recurrenceOverrides?.[recurrenceId] : undefined,
		data: event
	}),
		trigger = new Date(triggerAt);

	if(trigger < item.end.date && !item.end.isInTheFuture()) {
		return t("Missed reminder: {date}").replace("{date}", date);
	}

	if(trigger < item.start.date && !item.start.isInTheFuture()) {
		return t("Started: {date}").replace("{date}", date);
	}

	return date;
}

export function getParticipantStatusIcon(p:any): string[] {
	// error sending mail
	if(p.scheduleStatus) {
		if(p.scheduleStatus == "1.0") {
			return ['pending', t("Invite not sent yet"), 'orange'];
		}

		if(p.scheduleStatus.substring(0, 1) != "1") {
			return ['error', p.scheduleStatus, 'danger'];
		}
	}

	return statusIcons[p.participationStatus] ? statusIcons[p.participationStatus] : statusIcons["needs-action"];
}

function addEmailAction() {
	if(go) {
		go.openIcs = (p: any) => {
			const params = p.id ? {
				fileId:p.id
			} : {
				account_id: p.accountId,
				mailbox: p.mailbox,
				uid: p.uid,
				number: p.partId,
				encoding: p.encoding
			}
			go.Jmap.request({
				method: "CalendarEvent/loadICS",
				params,
				callback (options:any, success:boolean, response:any) {
					if (!success) {
						Window.alert(response.errors.join("<br />"), t("Error"));
					} else {
						go.openEventWindow(response.data);
					}
				}
			});
		}

		go.openEventWindow = (data:any, editable: boolean) => {
			const dlg = editable ? new EventWindow() : new EventDetailWindow();
			data.start = data.start ?? (new DateTime).format('Y-m-d\TH:00:00.000');
			data.showWithoutTime = data.showWithoutTime ?? client.user.calendarPreferences?.defaultDuration == null;
				data.duration = data.duration ?? client.user.calendarPreferences?.defaultDuration ?? "P1D";
				data.calendarId = data.calendarId ?? client.user.calendarPreferences?.defaultCalendarId;
			dlg.loadEvent(new CalendarItem({data:data, key: data.id ? data.id + "" : null}));
			dlg.show();

			return dlg;
		};


		if(GO.email) GO.email.handleITIP = async (container: HTMLUListElement, msg:{itip: {method:string, event: CalendarEvent|string, feedback?:string, recurrenceId?:string}} ) => {
			if(msg.itip) {
				if(!calendarStore.loaded) {
					// CalendarItem depends on the store being loaded
					await calendarStore.load();
				}
				const event = msg.itip.event,
					btns = E('div').cls('btns'),
					names: any = {accepted: t("Accept"), tentative: t("Maybe"), declined: t("Decline")},
					pressedNames: any = {accepted: t("Accepted"), tentative: t("Maybe"), declined: t("Declined")},
					updateBtns = (item: CalendarItem) => {

						btns.innerHTML = '';
						if(!item.calendarPrincipal){
							btns.append(
								E('button', t("Import")).cls('goui-button').on('click', _ => {
									item.save();
								}));
						} else {
							btns.append(
								E('div',
									...['accepted', 'tentative', 'declined'].map(s => E('button', item.calendarPrincipal?.participationStatus == s ? pressedNames[s] : names[s])
										.cls('goui-button')
										.cls('disabled', item.calendarPrincipal?.participationStatus == s)
										.cls('pressed', item.calendarPrincipal?.participationStatus == s)
										.on('click', _ => {
											item.updateParticipation(s as 'accepted'|'declined'|'tentative',() => {
												updateBtns(item);
											});
										})
									)
								).cls('goui group')

							);
						}
					};
				let text = {
					CANCEL: t("Cancellation"),
					REQUEST: t("Invitation"),
					NONE: t('Event'),
					REPLY: t('Reply'),
				}[msg.itip.method] || "Unable to process appointment information.";


				if(event && typeof event !== 'string') {
					let item = new CalendarItem({data:event, key:event.id ? event.id + "" : ''});

					if(msg.itip.recurrenceId && item.isRecurring) {
						item = item.patchedInstance(msg.itip.recurrenceId);
					}
					if(msg.itip.method === 'REQUEST' || msg.itip.method === 'NONE')
						updateBtns(item);

					if(item.start) {
						btns.append(E('button', t("Open Calendar")).cls('goui-button').on('click', _ => {
							router.goto("calendar/day/" + item.start.format('Y-m-d'));
						}));
					}

					if(msg.itip.method !== 'REPLY') {

						const date = item.start;

						text += ' "' + item.title + '" ' + t('at') + ' ' + date.format('D j M H:i')
					}

				} else {
					text += ', '+ (event ?? t('Unexisting event'));
				}

				const items = [text];

				if(msg.itip.feedback) {
					items.push(msg.itip.method != "REPLY" ? E("br") : ": ", msg.itip.feedback);
				}

				container.append(
					E('li', E('i', 'event').cls('icon'), E("div",  ...items).css({flex: "1"}), btns).cls('goui-toolbar')
				);
			}
		};

	}
}

export const mainPanel: {ui?:Main} = {};

modules.register(  {
	package: "community",
	name: "calendar",
	entities: [
		{
			name:"Calendar",
			permissions:[
				{value: 5, name: t("Read free/busy")},
				{value: 10,name: t("Read items")},
				{value: 20,name: t("Update private")},
				{value: 25,name: t("RSVP")},
				{value: 30,name: t("Write own")},
				{value: 35,name: t("Write all")},
				{value: 40,name: t("Delete")},
				{value: 50,name: t("Manage")}
			]
		},
		{
			name: "CalendarView",
			permissions: [
				{value: 10,name: t("Read")},
				{value: 30,name: t("Write")},
				{value: 50,name: t("Manage")}
			]
		},
		"CalendarCategory",
		{
			name: "ResourceGroup"
		},
		{
			name:"CalendarEvent",
			filters: [
				{name: 'text', type: "string", multiple: false, title: t("Query")},
				{name: 'title', type: "string", multiple: true, title: t("Title")},
				{name: 'description', type: "string", multiple: true, title: t("Description")},
				{name: 'location', type: "string", multiple: true, title: t("Location")},
				{name: 'calendarId', type: 'go.form.ComboBox', typeConfig: {
						fieldLabel: t("Calendar"),
						hiddenName: 'calendarId',
						anchor: '100%',
						emptyText: t("Please select..."),
						pageSize: 50,
						valueField: 'id',
						displayField: 'name',
						triggerAction: 'all',
						editable: true,
						selectOnFocus: true,
						forceSelection: true,
						store: {
							xtype: "gostore",
							fields: ['id', 'name'],
							entityStore: "Calendar",
							filters: {
								default: {
									permissionLevel: go.permissionLevels.write
								}
							}
						}
					}, multiple: true, title: t("Calendars")}
			],
			links: [{
				iconCls: 'entity ic-event red',
				linkWindow: async (entity:string, entityId) => {
					if(!calendarStore.loaded) {
						// CalendarItem depends on the store being loaded
						await calendarStore.load();
					}

					const dlg = go.openEventWindow({
							start:(new DateTime).addDays(1).format('Y-m-d\TH:00:00.000'),
							title: t('New event'),
							showWithoutTime: client.user.calendarPreferences?.defaultDuration == null,
							duration: client.user.calendarPreferences?.defaultDuration ?? "P1D",
							calendarId: client.user.calendarPreferences?.defaultCalendarId
						}, true);

					if(entity == "Contact") {
						try {
							const p = await principalDS.single("Contact:" + entityId);
							dlg.participantFld.addParticipant(p);
						} catch(e) {
							console.error(e);
						}
					}

					return dlg;
				},
				linkDetail:() =>  new EventDetail(),
				linkDetailCards () {

					var forth = new go.links.DetailPanel({
						link: {
							title: t("Upcoming appointments"),
							iconCls: 'icon ic-event orange',
							entity: "CalendarEvent",
							filter: null
						}
					});

					forth.store.setFilter('date', {eventsAfter: true});

					var past = new go.links.DetailPanel({
						link: {
							title: t("Past appointments"),
							iconCls: 'icon ic-event orange',
							entity: "CalendarEvent",
							filter: null
						}
					});

					past.store.setFilter('past', {eventsBefore: true});

					return [forth, past];
				}
			}]
		}
	],
	init () {
		//const user = client.user;


		addEmailAction();

		client.on("authenticated",  ({session}) => {


			client.user.calendarPreferences ||= {};
			if(!session.capabilities["go:community:calendar"]) {
				return; // User has no access to this module
			}
			mainPanel.ui = new Main()

			// OLD CODE
			async function showBadge() {
				const count = await go.Jmap.request({method: "CalendarEvent/countMine"});
				mainPanel.ui!.inboxBtn.hidden = count<1;
				GO.mainLayout.setNotification('calendar', count, 'orange');
			}
			go.Db.store("CalendarEvent").on("changes", () => {
				showBadge();
			});
			showBadge();
			// END OLD CODE

			const nav = (span:ValidTimeSpan, amount: number, ymd?: string) => {
					modules.openMainPanel("calendar");
					mainPanel.ui!.goto(new DateTime(ymd)).setSpan(span, amount);
				};
			router.add(/^calendar\/(month|list|week|day|year)\/(\d{4}-\d{2}-\d{2})$/, (span, ymd) => {
					nav(span as ValidTimeSpan, 0, ymd);
				})
				.add(/^calendar\/(days|weeks|split|custom)-(\d+)\/(\d{4}-\d{2}-\d{2})$/, (span, amount, ymd) => {
					nav(span as ValidTimeSpan, Math.min(parseInt(amount),373), ymd); // it fits on my machine
				}).add(/^calendarevent\/(\d+)$/, async (id) => {
					// for notification clicks
					const event = await jmapds('CalendarEvent').single(id);
					if(event)
						(new CalendarItem({data: event, key: id})).open();

				});

			modules.addMainPanel("community", "calendar", 'calendar', t('Calendar'), () => mainPanel.ui!);

			go.Alerts.on("beforeshow", function(alerts: any, alertConfig: any) {

				const alert = alertConfig.alert,
					msgs: {[key:string]: string} = {
						request: t('New invitation from {from}'),
						reply: t("Invitation updated by {from}"),
						created: t("New event created by {creator}")
					};
				//debugger;
				if(alert.entity == "CalendarEvent" || alert.entity == "Calendar") {

					alertConfig.panelPromise = alertConfig.panelPromise.then(async (panelCfg: any) => {

						let msg: string = msgs[alert.tag] || go.util.Format.shortDateTime(alertConfig.alert.recurrenceId || alertConfig.entity.start, true),
							time = go.util.Format.shortDateTime(alert.triggerAt);

						if(!msgs[alert.tag]) {
							// A reminder shown after the event started or ended, for example after the user was logged out
							msg = remindedEventState(alertConfig.entity, alert.recurrenceId, alert.triggerAt, msg);
						}

						if(alert.tag === 'created'){
							msg = msg.replace('{creator}', alert.data.creator);
						}
						if(alert.tag === 'reply' || alert.tag === 'request') {
							msg = msg.replace('{from}', alert.data.from?.personal ?? t("Unknown"));

							if(alert.tag === 'request') {
								const event = await jmapds("CalendarEvent").single(alert.entityId);
								if (event) {
									const item = new CalendarItem({key: alert.entityId + "", data: event});
									panelCfg.buttons = [
										{
											text: t('Accept'), handler: (btn: any) => {
												item.updateParticipation("accepted", () => btn.findParentByType("panel").destroy());
											}
										},
										{
											text: t('Maybe'), handler: (btn: any) => {
												item.updateParticipation("tentative", () => btn.findParentByType("panel").destroy())
											}
										},
										{
											text: t('Decline'), handler: (btn: any) => {
												item.updateParticipation("declined", () => btn.findParentByType("panel").destroy())
											}
										}
									];
								}
							}
						}
						panelCfg.title = Format.htmlEncode(alertConfig.entity.title);
						panelCfg.items = [{html: msg.htmlEncode()}];
						panelCfg.notificationBody = msg ; // for desktop notifications (no html)
						return panelCfg;
					});

				}
			});

			modules.addAccountSettingsPanel("community", "calendar", "calendar", t("Calendar"), "today", () => {
				return new PreferencesPanel();
			});

			// The calendar module has no "mayManage" right, so only admins may change its settings, like Module/set checks
			if(session.capabilities["go:community:calendar"].mayManage ?? client.user.isAdmin) {
				modules.addSystemSettingsPanel("community", "calendar", "calendar", t("Calendar"), "today", () => {
					return new SystemSettings();
				});
			}
		});


	}
});