go.User = new (Ext.extend(Ext.util.Observable, {
	loaded : false,
	authenticate: function(cb, scope) {
		return this.load();
	},

	load : function() {
		return go.Jmap.get().then((data) => {
			return this.onLoad(data);
		});
	},

	onLoad : function(session) {

		// we only want this in a httpOnly cookie for security
		delete session.accessToken;

		GO.settings.state = session.state;
		delete session.state;

		// Needed for every non-GET request when using the access token as cookie.
		Ext.Ajax.defaultHeaders['X-CSRF-Token'] = session.CSRFToken;

		// The security token of the old framework belongs to the access token, so it changes after logging in
		if(session.securityToken) {
			GO.securityToken = session.securityToken;
			Ext.Ajax.extraParams = Ext.apply(Ext.Ajax.extraParams || {}, {security_token: session.securityToken});
		}

		window.groupofficeCore.client.session = session;

		this.capabilities = go.Jmap.capabilities = session.capabilities;
		this.session = session;

		this.apiUrl = session.apiUrl;
		this.downloadUrl = session.downloadUrl;
		this.uploadUrl = session.uploadUrl;
		this.pageUrl = session.pageUrl;
		this.eventSourceUrl = session.eventSourceUrl;		
		this.loaded = true;
		this.apiVersion = session.version + "-" + session.cacheClearedAt;

		const prefersColorQuery = window.matchMedia('(prefers-color-scheme: dark)'),
			changeTheme = e => {
				if(document.body.classList.contains('system'))
					document.body.classList[e.matches ? 'add':'remove']('dark')
			}
		prefersColorQuery.addEventListener('change', changeTheme);

		// Ext.apply(this, session.user);
		return go.Db.store("User").single(session.userId).then((user) => {
			Ext.apply(this, user);
			// me.firstWeekDay = parseInt(user.firstWeekday);
			this.legacySettings(user);

			this.checkForNewDevices(user);

			document.body.classList.add(user.themeColorScheme);
			// for the color of the status bar when the page starts, see index.php
			localStorage.setItem('themeColorScheme', user.themeColorScheme);
			changeTheme(prefersColorQuery);
			window.groupofficeCore.updateThemeColor();

			go.ActivityWatcher.activity();
			go.ActivityWatcher.init(GO.settings.config.logoutWhenInactive);

			this.fireEvent("load", this);

			return this;
		});
		
	},

	checkForNewDevices(user) {
		for(const id in user.clients) {
			const client = user.clients[id];
			if(client.status === 'new') {
				Ext.Msg.show({
					title:'New ActiveSync device',
					msg: 'A new account was setup on your mobile device. Please confirm that it was you to enable this device'+
						': <br>'+client.version,
					buttons: Ext.Msg.YESNO,
					fn: (me,s) => {
						client.status = me == 'yes' ? 'allowed' : 'denied';
						go.Db.store("User").set({
							update: {[user.id]: {
								clients: user.clients
							}}
						})
					},
					icon: Ext.MessageBox.QUESTION
				});

			}
		}
	},
	
	legacySettings : function (user) {

		Ext.apply(GO.settings, {
			'user_id' : user.id
			,'avatarId' : user.avatarId
			,'has_admin_permission' : user.isAdmin
			,'username' : user.username
			,'displayName' : user.displayName
			,'email' : user.email
			,'thousands_separator' : user.thousandsSeparator
			,'decimal_separator' : user.decimalSeparator
			,'date_format' : user.dateFormat
			,'time_format' : user.timeFormat
			,'currency' : user.currency
			,'lastlogin' : user.lastLogin
			,'max_rows_list' : user.max_rows_list
			,'timezone' : user.timezone
			,'theme' : user.theme
			,'mute_sound' : user.mute_sound
			,'mute_reminder_sound' : user.mute_reminder_sound
			,'mute_new_mail_sound' : user.mute_new_mail_sound
			,'popup_reminders' : user.popup_reminders
			,'popup_emails' : user.popup_emails
			,'show_smilies' : user.show_smilies
			,'auto_punctuation' : user.auto_punctuation
			,'first_weekday' : user.firstWeekday
			,'sort_name' : user.sort_name
			,'list_separator' : user.listSeparator
			,'text_separatoe.r' : user.textSeparator
			,'modules' : []
		});
	},

	loadLegacyModules : function() {
			GO.settings.modules = {};
			var modules = go.Modules.getAvailable();
			for(var id in modules) {
				var m = modules[id];

				if(!m.enabled) {
					continue;
				}

				// The legacy module wins when a module has the same name, like community/email and the e-mail module or
				// community/files and the files module
				if(m.package && GO.settings.modules[m.name] && !GO.settings.modules[m.name].package) {
					continue;
				}

				GO.settings.modules[m.name] = m;
				// m.url = 
				GO.settings.modules[m.name].permission_level = m.permissionLevel;
				GO.settings.modules[m.name].read_permission = !!m.permissionLevel;
				GO.settings.modules[m.name].write_permission = m.permissionLevel >= go.permissionLevels.write;
			}


	},
	loadLegacyModuleScripts : function() {

		return new Promise(function(resolve, reject) {
			//legacy scripts loaded from scripts.inc.php
			var script = document.createElement('script');
			script.type = 'text/javascript';
			script.setAttribute('src', BaseHref + "views/Extjs3/modulescripts.php?mtime=" + go.User.modifiedAt + "-" + go.User.apiVersion);
			script.charset = 'utf-8';
			script.id = 'testing';
			script.defer = true;
			script.async = true;
			script.onload = function () {
				resolve();
			};
			script.onerror = function () {
				reject();
			};

			document.body.appendChild(script);
		});

	},
	isLoggedIn: function() {
		return !Ext.isEmpty(this.username);
	}
}));

// Update go.User when it's edited
GO.mainLayout.on("authenticated", function(){
	go.Db.store("User").on("changes", function(store, added, changed, deleted){
		if(changed.indexOf(go.User.id) > -1) {
			store.single(go.User.id).then((user) => {
				Ext.apply(go.User, user);
			});
		}
	});
})
