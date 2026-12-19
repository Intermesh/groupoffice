<?php
return [
		"name" => "Address Book",
		"description" => "Store contacts and organizations",

		'mayChangeAddressbooks' => 'Change address books',
		'mayExportContacts' => 'Export contacts',

		"emailTypes" => [
				"work" => "Work",
				"home" => "Home",
				"billing" => "Billing"
		],
		"phoneTypes" => [
				"work" => "Work",
				"home" => "Home",
				"cell" => "Mobile",
				"workcell" => "Work Mobile",
				"fax" => "Fax",
				"workfax" => "Work fax"
		],
		"addressTypes" => [
				"visit" => "Visit",
				"postal" => "Postal",
				"work" => "Work",
				"home" => "Home",
				"delivery" => 'Delivery'
		],
		"dateTypes" => [
				"birthday" => "Birthday",
				"anniversary" => "Anniversary",
				"action" => "Action"
		],
		"urlTypes" => [
				"homepage" => "Homepage",
				"facebook" => "Facebook",
				"twitter" => "Twitter",
				"linkedin" => "LinkedIn",
				"instagram" => "Instagram",
				"tiktok" => "TikTok"
		],

		"salutationTemplate" => 'Hi {{contact.firstName}}',
		'You do not have create permissions for this address book' => 'You do not have create permissions for this address book',
		'Organization not found' => 'Organization not found',
		'Press Enter or click the button to create it.' => 'Press Enter or click the button to create it.',
		'Make address book available in CardDAV' => 'Make address book available in CardDAV',
		'Organization or contact' => 'Organization or contact',
		'Unstar' => 'Unstar',
		'vCard (Virtual Contact File)' => 'vCard (Virtual Contact File)'
];
