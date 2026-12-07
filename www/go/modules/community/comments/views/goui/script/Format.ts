import {DateTime, Format} from "@intermesh/goui";

/**
 * The day of a comment for the header above the comments of that day, like "7 December".
 *
 * Puts the day and month in the order of the user's date format and adds the year when it isn't the current year.
 *
 * @param date The date of the comment
 */
export function formatCommentDay(date: string | DateTime): string {
	const d = (date instanceof DateTime ? date : new DateTime(date)).toTimezone(Format.timezone);

	let dayIndex = Format.dateFormat.indexOf('d');
	if (dayIndex == -1) {
		dayIndex = Format.dateFormat.indexOf('j');
	}
	let format = dayIndex > Format.dateFormat.indexOf('m') ? "F j" : "j F";

	if (d.getYear() !== new DateTime().toTimezone(Format.timezone).getYear()) {
		format += " Y";
	}

	return d.format(format);
}
