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

	// Only an administrator may set a secret without the password. Ask it first, like before, so a wrong password
	// doesn't leave a scanned secret in the app of the user.
	let currentPassword: string | undefined;
	if(!client.user.isAdmin) {
		while(true) {
			currentPassword = await Window.prompt({
				fieldType: "password",
				inputLabel: t("Current password", "core", "core"),
				title: t("Enable OTP Authenticator", "community", "otp"),
				text: t("Your system administrator requires you to setup two factor authentication", "community", "otp") + ". " +
					t("Provide your current password before you can enable OTP Authenticator.", "community", "otp")
			});

			if(!currentPassword) {
				if(settings.block) {
					// Setting up 2FA can't be skipped
					continue;
				}
				//user cancelled
				return;
			}

			try {
				// Only checks the password, it changes nothing
				await userDS.update(client.user.id, {currentPassword});
				break;
			} catch (e) {
				await Window.error(t("Wrong password", "core", "core"));
			}
		}
	}

	let secret: string;
	try {
		secret = await enableOTP(client.user.username, settings.countDown, settings.block, true);
	} catch(e) {
		//user cancelled
		return;
	}

	try {
		await userDS.update(client.user.id, currentPassword ? {otp: {secret}, currentPassword} : {otp: {secret}});
	} catch (e) {
		void Window.error(e);
	}
})
