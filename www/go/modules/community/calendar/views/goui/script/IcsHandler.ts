import {client, countVObjects, fileExtension, fileHandlers, fileHandlerStoredBlobId, fileHandlerText} from "@intermesh/groupoffice-core";
import {calendarStore, openEventWindow, t} from "./Index.js";
import {showIcsImport} from "./IcsImport.js";

/**
 * "Open with" for iCalendar files, like an attachment of an e-mail: a file with one event shows that event, which the
 * user can add to a calendar, and a file with more events is imported into a calendar that the user picks. The server
 * checks the permission on the file and on the calendar.
 */
export function registerIcsHandler() {
	fileHandlers.register({
		id: "community/calendar",
		get name() {
			return t("Calendar");
		},
		icon: "event",
		supports: item => fileExtension(item.name) == "ics" || (item.mediaType ?? "").toLowerCase() == "text/calendar",
		isDefault: () => true,
		open: async (item, target) => {
			const text = await fileHandlerText(item, target),
				count = countVObjects(text, "VEVENT");

			if (count == 0) {
				throw t("This file has no events");
			}

			// the dialogs need the calendars
			if (!calendarStore.loaded) {
				await calendarStore.load();
			}

			if (count > 1) {
				const blobId = await fileHandlerStoredBlobId(item, text, "text/calendar");
				showIcsImport({id: blobId, name: item.name, size: item.size}, client.user.calendarPreferences?.defaultCalendarId);
				return;
			}

			// The event isn't saved, unless the user has it already, like an invitation
			const result = await client.jmap("CalendarEvent/loadICS", item.blobId ? {blobId: item.blobId} : {fileId: target!.fileId});
			openEventWindow(result.data);
		}
	});
}
