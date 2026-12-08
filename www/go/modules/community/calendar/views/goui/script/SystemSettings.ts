import {checkbox, Component, containerfield, datasourceform, fieldset, t} from "@intermesh/goui";
import {jmapds, modules} from "@intermesh/groupoffice-core";

/**
 * System settings of the calendar module
 */
export class SystemSettings extends Component {
	private form;

	constructor() {
		super();
		this.title = t("Calendar");

		this.form = datasourceform({
				dataSource: jmapds("Module")
			},

			fieldset({},
				containerfield({
						name: "settings"
					},
					checkbox({label: t("Enable birthday calendar"), name: "enableBirthdayCalendar"})
				)
			)
		);

		this.items.add(this.form);

		const mod = modules.get("community", "calendar");

		if(mod) {
			void this.form.load(mod.id);
		}
	}

	onSubmit() {
		return this.form.submit();
	}
}
