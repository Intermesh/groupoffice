import {AclLevel, client, jmapds, main, modules, principalDS, userSettingsPanels} from "@intermesh/groupoffice-core";
import {Main} from "./Main.js";
import {
	BaseEntity,
	datasourcestore,
	DateTime,
	E,
	Format,
	INotification,
	router,
	t as coreT,
	translate,
	Window
} from "@intermesh/goui";
import {CalendarEvent, CalendarItem} from "./CalendarItem.js";
import {EventDetail, EventDetailWindow} from "./EventDetail.js";
import {PreferencesPanel} from "./PreferencesPanel";
import {SystemSettings} from "./SystemSettings.js";
import {EventWindow} from "./EventWindow";
import {CalendarAdapter} from "./CalendarAdapter";
import {registerIcsHandler} from "./IcsHandler.js";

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

/**
 * Show an event in a window
 *
 * @param data The event. It doesn't have to be saved, like one read from an ICS file.
 * @param editable Open the dialog that edits it instead of the one that shows it
 */
export function openEventWindow(data:any, editable = false) {
	const dlg = editable ? new EventWindow() : new EventDetailWindow();
	data.start = data.start ?? (new DateTime).format('Y-m-d\TH:00:00.000');
	data.showWithoutTime = data.showWithoutTime ?? client.user.calendarPreferences?.defaultDuration == null;
	data.duration = data.duration ?? client.user.calendarPreferences?.defaultDuration ?? "P1D";
	data.calendarId = data.calendarId ?? client.user.calendarPreferences?.defaultCalendarId;
	dlg.loadEvent(new CalendarItem({data:data, key: data.id ? data.id + "" : null}));
	dlg.show();

	return dlg;
}

/**
 * The invitation, cancellation or reply of an e-mail (iTIP), as the server processed it
 */
export interface Itip {
	method: string,
	event?: CalendarEvent | string,
	feedback?: string,
	recurrenceId?: string
}

/**
 * A bar with the invitation, cancellation or reply of an e-mail and the buttons to respond, for the e-mail modules
 *
 * @param itip The invitation as the server processed it when the message was opened
 * @param tagName "li" for the list of the old e-mail module
 */
export async function itipElement(itip: Itip, tagName: "li" | "div" = "div"): Promise<HTMLElement> {
	if(!calendarStore.loaded) {
		// CalendarItem depends on the store being loaded
		await calendarStore.load();
	}
	const event = itip.event,
		btns = E('div').cls('btns'),
		names: any = {accepted: t("Accept"), tentative: t("Maybe"), declined: t("Decline")},
		pressedNames: any = {accepted: t("Accepted"), tentative: t("Maybe"), declined: t("Declined")},
		updateBtns = (item: CalendarItem) => {

			btns.innerHTML = '';
			if(!item.key && item.calendarPrincipal) {
				// not in the user's calendar, like an invitation of another user in a shared mailbox: there is nothing to
				// respond to, the feedback says why
				return;
			}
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
	}[itip.method] || "Unable to process appointment information.";


	if(event && typeof event !== 'string') {
		let item = new CalendarItem({data:event, key:event.id ? event.id + "" : ''});

		if(itip.recurrenceId && item.isRecurring) {
			item = item.patchedInstance(itip.recurrenceId);
		}
		if(itip.method === 'REQUEST' || itip.method === 'NONE')
			updateBtns(item);

		if(item.start) {
			btns.append(E('button', t("Open Calendar")).cls('goui-button').on('click', _ => {
				router.goto("calendar/day/" + item.start.format('Y-m-d'));
			}));
		}

		if(itip.method !== 'REPLY') {

			const date = item.start;

			text += ' "' + item.title + '" ' + t('at') + ' ' + date.format('D j M H:i')
		}

	} else {
		text += ', '+ (event ?? t('Unexisting event'));
	}

	const items = [text];

	if(itip.feedback) {
		items.push(itip.method != "REPLY" ? E("br") : ": ", itip.feedback);
	}

	return E(tagName, E('i', 'event').cls('icon'), E("div",  ...items).css({flex: "1"}), btns).cls('goui-toolbar');
}

function addEmailAction() {
	if(window.go) {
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

		go.openEventWindow = openEventWindow;


		if(GO.email) GO.email.handleITIP = async (container: HTMLUListElement, msg:{itip?: Itip}) => {
			if(msg.itip) {
				container.append(await itipElement(msg.itip, 'li'));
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
			filters: {
				text: {
					type: "string",
					multiple: false,
					title: t("Query")
				},
				title: {
					type: "string",
					multiple: true,
					title: t("Title")
				},
				description: {
					type: "string",
					multiple: true,
					title: t("Description")
				},
				location: {
					type: "string",
					multiple: true,
					title: t("Location")
				},
				calendarId: {
					type: 'go.form.ComboBox',
					typeConfig: {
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
									permissionLevel: AclLevel.WRITE
								}
							}
						}
					},
					multiple: true,
					title: t("Calendars")
				}
			},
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

	panels: {
		calendar: {
			cmp: Main,
			title: t("Calendar"),
			routes: {
				'^calendar/(month|list|week|day|year)/(\\d{4}-\\d{2}-\\d{2})$'(span, ymd){
					this.show();
					this.goto(new DateTime(ymd)).setSpan(span as ValidTimeSpan, 0);
				},
				'^calendar/(days|weeks|split|custom)-(\\d+)/(\\d{4}-\\d{2}-\\d{2})$'(span, amount, ymd) {
					this.show();
					this.goto(new DateTime(ymd)).setSpan(span as ValidTimeSpan, Math.min(parseInt(amount),373));
				},
				async '^calendarevent/(\\d+)$' (id)  {
					// for notification clicks
					this.show();
					const event = await jmapds('CalendarEvent').single(id);
					if(event)
						(new CalendarItem({data: event, key: id})).info();

				}
			}
		}

	},

	userSettingsPanels: [PreferencesPanel],
	systemSettingsPanels: [SystemSettings],

	extensions: {
		// the invitations in messages of the new e-mail module
		"community/email/messageInvitations": [(itip: Itip) => itipElement(itip)]
	},

	init () {
		//const user = client.user;


		addEmailAction();

		client.on("authenticated", ({session}) => {
			if (session.capabilities["go:community:calendar"]) {
				registerIcsHandler();
			}
		});

		client.on("authenticated",  ({session}) => {


			client.user.calendarPreferences ||= {};
			if(!session.capabilities["go:community:calendar"]) {
				return; // User has no access to this module
			}

			// // OLD CODE
			// async function showBadge() {
			// 	const count = await go.Jmap.request({method: "CalendarEvent/countMine"});
			// 	mainPanel.ui!.inboxBtn.hidden = count<1;
			// 	GO.mainLayout.setNotification('calendar', count, 'orange');
			// }
			// go.Db.store("CalendarEvent").on("changes", () => {
			// 	showBadge();
			// });
			// showBadge();
			// // END OLD CODE


			// TODO: Move to entity register?
			main.notifier.regRenderer('CalendarEvent', (alert, closeFn) => {
				const entity = alert.entityData
				const msg = {
					title: entity.title,
					icon: {name:'event', color: 'red'},
					category: 'event'
				} as any;
				switch(alert.tag) {
					case 'created':
						msg.text = t("New event created by {creator}").replace('{creator}', alert.data.creator);
						break;
					case 'reply':
						msg.text = t("Invitation updated by {from}").replace('{from}', alert.data.from?.personal ?? t("Unknown"));
						break;
					case 'request':
						msg.text = t('New invitation from {from}').replace('{from}', alert.data.from?.personal ?? t("Unknown"));
						const item = new CalendarItem({key: alert.entityId + "", data: entity});
						msg.actions = {
							primary: {run:() => { item.updateParticipation("accepted", () => closeFn()); }},
							secondary: {run:() => { item.updateParticipation("declined", () => closeFn()); }}
						};
						break;
					default: // normal Event alert

						// The occurrence in the time zone of the user, also for an all-day event or a changed occurrence
						const occurrence = new CalendarItem({
								key: alert.entityId + (alert.recurrenceId ? "/" + alert.recurrenceId : ""),
								recurrenceId: alert.recurrenceId ?? undefined,
								override: alert.recurrenceId ? entity.recurrenceOverrides?.[alert.recurrenceId] : undefined,
								data: entity
							}),
							startTime = occurrence.start;

						if(entity.showWithoutTime) {
							// "Today", as the reminder of an all-day event triggers at 9:00, after the start
							msg.text = Format.smartDateTime(startTime, false);
						} else {
							const diff = (new DateTime()).diff(startTime);
							diff.seconds = 0;

							// A reminder can be shown after the start, for example at the next login
							msg.text = (startTime.isInTheFuture() ? t("Starts {diff} ({startTime})") : t("Started {diff} ({startTime})"))
								.replace("{diff}", diff.format("T"))
								.replace("{startTime}", Format.smartDateTime(startTime));
						}

						if(entity.location) {
							msg.text += ", " + (entity.location.indexOf('http') === 0 ? "Online" : entity.location);
						}
				}
				return msg as INotification;
			});

		});

	}
});