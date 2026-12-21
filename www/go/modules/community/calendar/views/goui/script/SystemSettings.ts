import {checkbox, containerfield, Fieldset, t} from "@intermesh/goui";

/**
 * System settings of the calendar module, shown in the module dialog. The dialog's form loads and saves the "settings"
 * of the module.
 */
export class SystemSettings extends Fieldset {
	constructor() {
		super();
		this.legend = t("Calendar", "community", "calendar");

		this.items.add(
			containerfield({
					name: "settings"
				},
				checkbox({label: t("Enable birthday calendar", "community", "calendar"), name: "enableBirthdayCalendar"})
			)
		);
	}
}
