import {btn, checkbox, comp, datefield, DateField, fieldset, form, Form, tbar, textarea, textfield, Window} from "@intermesh/goui";
import {t} from "./translate.js";
import {EmailAccount, VacationResponse, vacationResponseDS} from "./Index.js";
import {dayToUtc, utcToDay} from "./rules.js";

/**
 * The automatic reply of an account (VacationResponse), the rule "Out of office" in its filters
 */
export class VacationWindow extends Window {
	private readonly form: Form;
	private readonly fromField: DateField;
	private readonly toField: DateField;

	constructor(private readonly account: EmailAccount) {
		super();
		this.title = t("Automatic reply") + ": " + account.username;
		this.width = 600;
		this.modal = true;
		this.resizable = true;

		this.items.add(
			this.form = form({
					cls: "vbox fit",
					handler: () => this.save()
				},
				fieldset({flex: 1, cls: "flow scroll"},
					comp({
						tagName: "p",
						text: t("Replies once every 3 days to each sender, between the dates when they are given.")
					}),
					checkbox({name: "isEnabled", type: "switch", label: t("Send an automatic reply")}),
					comp({cls: "hbox gap"},
						this.fromField = datefield({name: "fromDate", label: t("From"), flex: 1}),
						this.toField = datefield({name: "toDate", label: t("Until"), flex: 1})
					),
					textfield({name: "subject", label: t("Subject"), placeholder: t("Out of office")}),
					textarea({name: "textBody", label: t("Message"), required: true, autoHeight: true, cls: "email-vacation-message"})
				),
				tbar({},
					"->",
					btn({type: "submit", cls: "filled primary", text: t("Save")})
				)
			)
		);
	}

	/**
	 * Read the reply from the server, which reads it from the filters
	 */
	public async load() {
		try {
			const vacation = await vacationResponseDS.single(this.account.id);
			this.form.value = {
				isEnabled: vacation.isEnabled,
				fromDate: utcToDay(vacation.fromDate),
				toDate: utcToDay(vacation.toDate),
				subject: vacation.subject ?? "",
				textBody: vacation.textBody ?? ""
			};
		} catch (e: any) {
			void Window.error(e.description ?? e);
			this.close();
		}
	}

	private async save() {
		const value = this.form.value;
		const fromDate = dayToUtc(value.fromDate, false), toDate = dayToUtc(value.toDate, true);
		if (fromDate && toDate && fromDate > toDate) {
			this.toField.setInvalid(t("The end date can't be before the start date"));
			return;
		}
		try {
			this.mask();
			await vacationResponseDS.update(this.account.id, {
				isEnabled: value.isEnabled,
				fromDate,
				toDate,
				subject: value.subject.trim() || null,
				textBody: value.textBody
			} as Partial<VacationResponse>);
			this.close();
		} catch (e: any) {
			void Window.error(e.description ?? e.message ?? e);
		} finally {
			this.unmask();
		}
	}
}

/**
 * Open the automatic reply of an account
 */
export function showVacation(account: EmailAccount): VacationWindow {
	const win = new VacationWindow(account);
	win.show();
	void win.load();
	return win;
}
