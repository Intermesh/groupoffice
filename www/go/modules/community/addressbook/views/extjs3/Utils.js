go.modules.community.addressbook.Utils = {
	
	findPreferredType : function(items, types, returnAny) {
		var result;
		for(var i = 0, l = types.length; i < l; i++) {
			result = items.find(function(item){
				return item.type === types[i];
			});			
			
			if(result) {
				return result;
			}
		};
		
		if(returnAny && items.length) {
			return items[0];
		}
		
		return false;		
	},


	transformUrl: function(url, type) {

		// Only http and https. Other schemes like javascript: would run when the link is clicked.
		if(/^https?:\/\//i.test(url.trim())) {
			return url.trim();
		}

		switch(type) {
			case "twitter":
				return "https://twitter.com/" + url;

			case "facebook":
				return "https://www.facebook.com/" + url;

			case "linkedin":
				return "https://linkedin.com/in/" + url;

			default:
				return 'http://' + url;
		}
	}
	
};
