import {Account, client, modules, userDS,} from "@intermesh/groupoffice-core";
import {Settings} from "./Settings";
import {OtpSettingsFieldset} from "./OtpSettingsFieldset.js";
import {enableOTP} from "./EnableOTPWindow.js";
import {t, Window} from "@intermesh/goui";


modules.register({
	package: "community",
	name: "otp",
	systemSettingsPanels: [Settings],
});

Account.patch(function() {
	this.form!.items.insert(-2, new OtpSettingsFieldset());
})

client.on("authenticated", async () => {

	if(client.user.otp != null) {
		return;
	}

	const settings = modules.get("community", "otp")!.settings,
		isEnforced = settings.enforceForGroupId && client.user.groups.indexOf(settings.enforceForGroupId + "") > -1;

	if(!isEnforced) {
		return;
	}

	// The LDAP server enforces 2FA itself, which the LDAP authenticator checks
	if((client.user.authenticators ?? []).indexOf("ldap") > -1) {
		return;
	}

	let secret: string;
	try {
		secret = await enableOTP(client.user.username, settings.countDown, settings.block, true);
	} catch(e) {
		//user cancelled
		return;
	}

	// Only an administrator may set a secret without the password
	let currentPassword: string | undefined;
	while(true) {
		if(!client.user.isAdmin) {
			currentPassword = await Window.prompt({
				fieldType: "password",
				inputLabel: t("Current password"),
				title: t("Enable OTP Authenticator"),
				text: t("Provide your current password before you can enable OTP Authenticator.")
			});

			if(!currentPassword) {
				//user cancelled
				return;
			}
		}

		try {
			await userDS.update(client.user.id, currentPassword ? {otp: {secret}, currentPassword} : {otp: {secret}});
			return;
		} catch (e: any) {
			if(!currentPassword) {
				void Window.error(e);
				return;
			}
			// A wrong password, ask again
			await Window.error(t("Wrong password"));
		}
	}
})
