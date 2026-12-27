import {btn, checkbox, comp, displayfield, fieldset, Format, select, tbar, win} from "@intermesh/goui";
import {client} from "@intermesh/groupoffice-core";
import {calendarStore, t} from "./Index.js";

/**
 * Ask in which calendar the events of an ICS file go, import them and show the result
 *
 * @param blob The uploaded file
 * @param calendarId The calendar that's selected at first
 * @param store The calendars to choose from
 * @param imported Called after the import, to show the new events
 */
export function showIcsImport(blob: {id: string, name: string, size?: number}, calendarId?: string, store = calendarStore, imported?: () => void) {
	const calendarSelect = select({
			label: t('Calendar'), name: 'calendarId', required: true, flex: '1 30%',value:calendarId,
			store, valueField: 'id', textRenderer: (r: any) => r.name,
		}),
		uidCheckbox = checkbox({name:'ignoreUID', label: t('Import events as new (Ignore UID)')}),
		statusReport = comp({hidden:true}),
		bbar = tbar({},'->',btn({text:t('Start'), handler: (b) => {
				w.mask();
				b.disabled = true;
				client.jmap("CalendarEvent/import", {
					blobIds:[blob.id],
					calendarId:calendarSelect.value,
					ignoreUid: uidCheckbox.value
				}, 'pIcs').then(r => {
					w.unmask();
					imported?.();
					let statuses = [];
					if(r.saved) {
						statuses.push(displayfield({icon: 'done', cls:'green',value: t('Imported %s events successful.').replace('%s', r.saved)}));
					}
					if(r.skipped > 0) {
						statuses.push(displayfield({icon: 'remove_done', cls:'orange',value: t('Skipped %s event(s) because UID already existed.').replace('%s', r.skipped)}));
					}
					if(r.failed > 0) {
						statuses.push(
							displayfield({icon: 'cancel', cls:'red',value: t('%s events were not imported.').replace('%s', r.failed)}),
							// The reasons hold text of the imported file, like the UID of an event
							displayfield({label:t('Reasons'), html: '<ul>' + Object.values(r.failureReasons as Record<string, string>).map(reason => '<li>' + Format.escapeHTML(reason) + '</li>').join('') + '</ul>'})
						);
					}
					calendarSelect.hidden = true;
					statusReport.hidden = false;
					statusReport.items.add(...statuses);
					bbar.hidden = true;
					uidCheckbox.hidden = true;
				}).catch(e => {
					alert(t('ICS file could not be imported, error: ') + e.message);
					w.close();
				});
			}}));
	const w = win({title: t('Import ICS file'), width: 500},
		fieldset({cls:'pad flow'},
			comp({cls:'pad',text:t('Import')+ ' '+blob.name + (blob.size ? ' ('+Format.fileSize(blob.size)+')' : '')}),
			calendarSelect, uidCheckbox,statusReport
		),
		bbar
	);
	w.show();

}
