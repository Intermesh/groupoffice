go.form.PasswordGeneratorField = Ext.extend(Ext.form.TriggerField, {
	inputType: 'password',
	fieldLabel: t("Password"),
	name: 'password',
	autocomplete: 'new-password',
	triggerConfig: {
		tag: "button",
		type: "button",
		//tabindex: -1,
		cls: "x-form-trigger ic-refresh",
		'ext:qtip': t("Generate password")
	},
	initComponent: function() {
		go.form.PasswordGeneratorField.superclass.initComponent.call(this);

		this.addEvents({generated: true});
		
		this.on("afterrender", function(field) {
			//clear browser autofill from firefox
			setTimeout(function(){
				field.reset();
			}, 500);							
		});
	},
	/**
	 * Length of a generated password: at least 12 characters, or longer when the field or the
	 * "Minimum password length" system setting requires it
	 *
	 * @returns {number}
	 */
	getGeneratedPasswordLength: function() {
		const settings = go.Modules.get("core", "core").settings;
		return Math.max(12, this.minLength || 0, parseInt(settings.passwordMinLength) || 0);
	},

	onTriggerClick: function () {
		const pass = this.generatePassword(this.getGeneratedPasswordLength());
		this.setValue(pass);
		this.fireEvent('generated', this, pass);
		
		go.util.copyTextToClipboard(pass);
		
		Ext.MessageBox.alert(t("Password", "users"), t("The generated password has been copied to your clipboard.")); // + ": " + Ext.util.Format.htmlEncode(pass)

		
	},

	generatePassword: function (length) {

		var charsets = [
			"abcdefghijklmnopqrstuvwxyz",
			"ABCDEFGHIJKLMNOPQRSTUVWXYZ",
			"1234567890",
			"!@#$%^&*"];

		var pass = "";
		var i;

		//take one from each
		for (var x = 0; x < charsets.length; x++) {
			i = Math.floor(Math.random() * charsets[x].length);
			pass += charsets[x].charAt(i);
		}

		var combined = charsets.join("");

		length -= charsets.length;

		for (var x = 0; x < length; x++)
		{
			i = Math.floor(Math.random() * combined.length);
			pass += combined.charAt(i);
		}
		return pass;

	}
});

