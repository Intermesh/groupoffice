<?php

namespace go\core\demo;

use DateInterval;
use DateTimeZone;
use go\core\util\DateTime;

/**
 * The demo scenario: one fictional web and IT agency, "Lakeside Digital", with its team, customers, projects,
 * meetings, tasks, invoices and support tickets.
 *
 * Every module's demo() reads its part from here, so the data tells one story: the meeting with a customer is
 * linked to that customer and its project, the hours on a project end up on its invoice, and so on.
 *
 * All dates are relative to the moment the demo is generated. Days are counted in working days (Monday to
 * Friday) from today, so the current week is always filled and nothing falls on a weekend. Regenerate the demo
 * to move everything along with the calendar.
 *
 * All names are invented. E-mail addresses use the reserved ".example" top level domain (RFC 2606), so nothing
 * can ever be delivered to a real mailbox.
 *
 * @example
 * ```
 * docker compose exec --user www-data groupoffice ./www/cli.php core/System/demo
 * ```
 */
class Scenario
{
	const COMPANY = 'Lakeside Digital';
	const DOMAIN = 'lakeside.example';
	const STREET = '12 Lakeshore Drive';
	const CITY = '3584 AB Utrecht';

	/**
	 * The team. The first one uses the existing "demo" login of the online demo.
	 *
	 * key => [username, display name, job title, hourly costs, hourly revenue, minutes per weekday (default 8 hours
	 * Monday to Friday)]
	 */
	public static function team(): array
	{
		return [
			'olivia' => ['demo', 'Olivia Bennett', 'Project manager', 55, 95],
			'daniel' => ['daniel', 'Daniel Hughes', 'Managing director', 70, 120],
			'priya' => ['priya', 'Priya Raman', 'Lead developer', 60, 105],
			'lucas' => ['lucas', 'Lucas Moreau', 'Front-end developer', 45, 85],
			'sofia' => ['sofia', 'Sofia Lindqvist', 'UX designer', 50, 90],
			'mark' => ['mark', 'Mark de Vries', 'Back-end developer', 50, 90],
			'hannah' => ['hannah', 'Hannah Okafor', 'Support engineer', 40, 75],
			'tom' => ['tom', 'Tom Becker', 'System administrator', 50, 90],
			'emily' => ['emily', 'Emily Carter', 'Office and finance manager', 40, 0, [480, 480, 480, 480, 0]],
			'ruben' => ['ruben', 'Ruben Alvarez', 'Junior developer', 30, 65],
		];
	}

	/**
	 * Customer organizations with their contact persons.
	 */
	public static function customers(): array
	{
		return [
			'harborview' => [
				'name' => 'Harborview Dental Clinic',
				'domain' => 'harborviewdental.example',
				'phone' => '+1 555 0143 200',
				'street' => '18 Harbor Street', 'zip' => '04101', 'city' => 'Portland', 'state' => 'ME', 'country' => 'US',
				'notes' => 'Dental practice with three locations. New website with online appointment booking, live before the summer campaign.',
				'contacts' => [
					'grace' => ['Grace', 'Whitfield', 'Practice manager', '+1 555 0143 210'],
					'owen' => ['Owen', 'Price', 'Dentist and co-owner', '+1 555 0143 211'],
				],
			],
			'greenleaf' => [
				'name' => 'Greenleaf Organic Market',
				'domain' => 'greenleafmarket.example',
				'phone' => '+44 20 7946 0321',
				'street' => '7 Mill Lane', 'zip' => 'BS1 4DJ', 'city' => 'Bristol', 'state' => '', 'country' => 'GB',
				'notes' => 'Organic grocery chain with twelve stores. Redesign of the webshop with click and collect.',
				'contacts' => [
					'noah' => ['Noah', 'Feldman', 'Head of marketing', '+44 20 7946 0322'],
					'ava' => ['Ava', 'Lim', 'E-commerce coordinator', '+44 20 7946 0323'],
				],
			],
			'meridian' => [
				'name' => 'Meridian Logistics',
				'domain' => 'meridianlogistics.example',
				'phone' => '+31 10 555 0190',
				'street' => 'Havenweg 120', 'zip' => '3089 JB', 'city' => 'Rotterdam', 'state' => '', 'country' => 'NL',
				'notes' => 'Freight forwarder. We built and host their customer portal and have a monthly support contract.',
				'contacts' => [
					'victor' => ['Victor', 'Hale', 'IT manager', '+31 10 555 0191'],
					'nina' => ['Nina', 'Kowalski', 'Customer service lead', '+31 10 555 0192'],
				],
			],
			'brookside' => [
				'name' => 'Brookside Public Library',
				'domain' => 'brooksidelibrary.example',
				'phone' => '+1 555 0177 400',
				'street' => '250 Main Street', 'zip' => '05401', 'city' => 'Burlington', 'state' => 'VT', 'country' => 'US',
				'notes' => 'Public library. Accessibility audit of the website (WCAG 2.2 AA), finished and invoiced.',
				'contacts' => [
					'laura' => ['Laura', 'Chen', 'Head librarian', '+1 555 0177 401'],
				],
			],
			'summit' => [
				'name' => 'Summit Bike Rentals',
				'domain' => 'summitbikes.example',
				'phone' => '+49 8821 555 060',
				'street' => 'Bahnhofstraße 4', 'zip' => '82467', 'city' => 'Garmisch-Partenkirchen', 'state' => '', 'country' => 'DE',
				'notes' => 'Bike rental with an online booking form we maintain. Small jobs on hourly basis.',
				'contacts' => [
					'jake' => ['Jake', 'Morrison', 'Owner', '+49 8821 555 061'],
				],
			],
			'clearwater' => [
				'name' => 'Clearwater Architects',
				'domain' => 'clearwaterarchitects.example',
				'phone' => '+32 3 555 0280',
				'street' => 'Meir 88', 'zip' => '2000', 'city' => 'Antwerp', 'state' => '', 'country' => 'BE',
				'notes' => 'Architecture firm of 25 people. Moving from a file server and Exchange to an intranet with shared calendars. Quote sent.',
				'contacts' => [
					'isabel' => ['Isabel', 'Navarro', 'Office manager', '+32 3 555 0281'],
					'pieter' => ['Pieter', 'Claes', 'Partner', '+32 3 555 0282'],
				],
			],
		];
	}

	/**
	 * Projects. Days are working days relative to today.
	 *
	 * status: active, finished or planned
	 * team: key => budget in hours
	 * milestones: [name, due day]
	 * hours: who books hours, from which day until which day (exclusive), hours per day, description
	 */
	public static function projects(): array
	{
		return [
			'harborview-web' => [
				'name' => 'Harborview Dental: website and online booking',
				'customer' => 'harborview', 'contact' => 'grace',
				'status' => 'active', 'start' => -30, 'due' => 15,
				'description' => 'New responsive website for three locations with online appointment booking linked to the practice agenda.',
				'team' => ['olivia' => 40, 'sofia' => 60, 'lucas' => 120, 'mark' => 80],
				'milestones' => [['Design', -12], ['Development', 8], ['Launch', 15]],
				'hours' => [
					['sofia', -30, -12, 6, 'Design and clickable prototype'], ['lucas', -14, 0, 5, 'Front-end location pages and booking form'],
					['mark', -10, 0, 4, 'Booking API connection'], ['olivia', -30, 0, 1, 'Project management and customer contact'],
				],
			],
			'greenleaf-shop' => [
				'name' => 'Greenleaf Market: webshop redesign',
				'customer' => 'greenleaf', 'contact' => 'noah',
				'status' => 'active', 'start' => -15, 'due' => 40,
				'description' => 'Redesign of the webshop with click and collect per store and a product import from the stock system.',
				'team' => ['olivia' => 30, 'sofia' => 50, 'priya' => 80, 'ruben' => 100],
				'milestones' => [['UX research and wireframes', -2], ['Visual design', 10], ['Build and product import', 30], ['Go live', 40]],
				'hours' => [
					['sofia', -15, 0, 3, 'UX research and wireframes'], ['priya', -8, 0, 3, 'Technical design product import'],
					['ruben', -5, 0, 6, 'Shop theme setup'], ['olivia', -15, 0, 1, 'Project management and customer contact'],
				],
			],
			'meridian-portal' => [
				'name' => 'Meridian Logistics: customer portal phase 2',
				'customer' => 'meridian', 'contact' => 'victor',
				'status' => 'active', 'start' => -45, 'due' => 20,
				'description' => 'Phase 2 of the customer portal: shipment tracking per container, CSV exports and single sign-on.',
				'team' => ['priya' => 120, 'mark' => 100, 'tom' => 30],
				'milestones' => [['Shipment tracking', -20], ['CSV exports', 2], ['Single sign-on', 20]],
				'hours' => [
					['priya', -45, 0, 4, 'Shipment tracking and CSV exports'], ['mark', -45, -10, 4, 'Tracking API integration'],
					['tom', -25, -15, 2, 'Staging environment and load tests'],
				],
			],
			'brookside-audit' => [
				'name' => 'Brookside Library: accessibility audit',
				'customer' => 'brookside', 'contact' => 'laura',
				'status' => 'finished', 'start' => -40, 'due' => -10,
				'description' => 'Audit of the website against WCAG 2.2 AA, report with findings and fixes for the templates.',
				'team' => ['sofia' => 24, 'lucas' => 40],
				'milestones' => [['Audit', -25], ['Report and fixes', -10]],
				'hours' => [
					['sofia', -40, -25, 2, 'Accessibility audit'], ['lucas', -30, -10, 2, 'Template fixes'],
				],
			],
			'clearwater-intranet' => [
				'name' => 'Clearwater Architects: intranet and migration',
				'customer' => 'clearwater', 'contact' => 'isabel',
				'status' => 'planned', 'start' => 5, 'due' => 45,
				'description' => 'Move 25 users from a file server and Exchange to GroupOffice with shared calendars, project folders and document editing.',
				'team' => ['olivia' => 20, 'tom' => 60, 'hannah' => 30],
				'milestones' => [['Inventory and plan', 10], ['Migration weekend', 30], ['Training', 45]],
				'hours' => [],
			],
		];
	}

	/**
	 * Meetings. A weekly team standup recurs; the others are single meetings around today.
	 *
	 * [title, day, start time, duration in minutes, location, organizer, attendees, customer contacts, project]
	 */
	public static function meetings(): array
	{
		$jitsi = 'https://meet.jit.si/lakeside-';
		return [
			['Customer kickoff Greenleaf webshop', -15, '10:00', 90, 'Greenleaf head office, Bristol', 'olivia', ['sofia', 'priya'], ['greenleaf.noah', 'greenleaf.ava'], 'greenleaf-shop'],
			['Design review Harborview website', -12, '14:00', 60, $jitsi . 'harborview-design', 'sofia', ['olivia', 'lucas'], ['harborview.grace'], 'harborview-web'],
			['Accessibility report walkthrough', -10, '15:00', 60, $jitsi . 'brookside-report', 'sofia', ['lucas'], ['brookside.laura'], 'brookside-audit'],
			['Quarterly review with Meridian', -6, '11:00', 60, 'Meridian Logistics, Rotterdam', 'daniel', ['priya', 'olivia'], ['meridian.victor'], 'meridian-portal'],
			['Lunch and learn: WCAG 2.2', -3, '12:30', 60, 'Kitchen', 'sofia', ['lucas', 'ruben', 'mark', 'priya'], [], null],
			['Wireframe feedback Greenleaf', -1, '13:30', 60, $jitsi . 'greenleaf-wireframes', 'sofia', ['olivia', 'ruben'], ['greenleaf.ava'], 'greenleaf-shop'],
			['Booking flow demo for Harborview', 0, '14:00', 45, $jitsi . 'harborview-booking', 'olivia', ['lucas', 'mark'], ['harborview.grace', 'harborview.owen'], 'harborview-web'],
			['Clearwater intranet: scope call', 0, '16:00', 30, 'Microsoft Teams', 'olivia', ['tom'], ['clearwater.isabel'], 'clearwater-intranet'],
			['CSV export performance session', 1, '10:00', 120, 'Meeting room Lake', 'priya', ['mark'], [], 'meridian-portal'],
			['1:1 Daniel and Olivia', 1, '15:30', 30, 'Daniel\'s office', 'daniel', ['olivia'], [], null],
			['Support contract renewal Meridian', 2, '11:00', 45, $jitsi . 'meridian-contract', 'daniel', ['hannah'], ['meridian.victor', 'meridian.nina'], 'meridian-portal'],
			['Visual design presentation Greenleaf', 3, '10:30', 60, 'Greenleaf head office, Bristol', 'sofia', ['olivia', 'priya'], ['greenleaf.noah'], 'greenleaf-shop'],
			['Server maintenance window', 4, '18:00', 120, 'Remote', 'tom', ['hannah'], [], null],
			['Clearwater intranet kickoff', 5, '09:30', 120, 'Clearwater Architects, Antwerp', 'olivia', ['tom', 'hannah', 'daniel'], ['clearwater.isabel', 'clearwater.pieter'], 'clearwater-intranet'],
			['Content deadline Harborview', 7, '09:00', 30, $jitsi . 'harborview-content', 'olivia', ['lucas'], ['harborview.grace'], 'harborview-web'],
			['Go-live checklist Harborview', 13, '14:00', 60, 'Meeting room Lake', 'olivia', ['lucas', 'mark', 'tom'], [], 'harborview-web'],
		];
	}

	/**
	 * The recurring team meetings: [title, weekday (1 = Monday), start time, duration, location, organizer, every n weeks]
	 */
	public static function recurringMeetings(): array
	{
		return [
			['Team standup', 1, '09:30', 15, 'https://meet.jit.si/lakeside-standup', 'olivia', 1],
			['Sprint review and planning', 5, '15:00', 60, 'Meeting room Lake', 'priya', 2],
		];
	}

	/**
	 * Tasks: [title, responsible, due day, percent complete, project or null, customer contact or null]
	 */
	public static function tasks(): array
	{
		return [
			['Send final page texts to Harborview', 'olivia', -2, 0, 'harborview-web', 'harborview.grace'],
			['Connect booking form to the practice agenda API', 'mark', 3, 60, 'harborview-web', null],
			['Build location pages', 'lucas', 1, 80, 'harborview-web', null],
			['Test booking flow on iOS and Android', 'lucas', 0, 0, 'harborview-web', null],
			['Prepare go-live checklist', 'olivia', 12, 0, 'harborview-web', null],
			['Write wireframes for click and collect', 'sofia', -1, 100, 'greenleaf-shop', null],
			['Map stock system fields for product import', 'priya', 4, 30, 'greenleaf-shop', 'greenleaf.ava'],
			['Collect store opening hours from all twelve stores', 'ruben', 0, 50, 'greenleaf-shop', 'greenleaf.noah'],
			['Moodboard and color palette', 'sofia', 6, 0, 'greenleaf-shop', null],
			['Speed up CSV export of shipments', 'priya', 1, 40, 'meridian-portal', null],
			['Set up SAML single sign-on test environment', 'tom', 8, 0, 'meridian-portal', 'meridian.victor'],
			['Plan migration weekend with Clearwater', 'olivia', 4, 0, 'clearwater-intranet', 'clearwater.isabel'],
			['Inventory of shared folders and mailboxes', 'tom', 9, 0, 'clearwater-intranet', null],
			['Send accessibility report to Brookside', 'sofia', -10, 100, 'brookside-audit', 'brookside.laura'],
			['Renew SSL certificates on the hosting cluster', 'tom', -1, 0, null, null],
			['Verify last night\'s backups', 'tom', 0, 0, null, null],
			['Approve hours of last week', 'olivia', 0, 0, null, null],
			['Send invoices for this month', 'emily', 2, 0, null, null],
			['Prepare quarterly figures', 'daniel', 6, 20, null, null],
			['Order a second monitor for Ruben', 'emily', -3, 100, null, null],
		];
	}

	/**
	 * Support tickets: [title, customer contact, assignee, day reported, percent complete, project or null, messages]
	 *
	 * messages: [author (team key or customer contact), day, text]
	 */
	public static function tickets(): array
	{
		return [
			['CSV export of shipments times out', 'meridian.nina', 'priya', -3, 50, 'meridian-portal', [
				['meridian.nina', -3, "Exporting all shipments of last month to CSV stops after about a minute with an error. Smaller periods work fine."],
				['hannah', -3, "Thanks Nina, I can reproduce it with a full month. Priya will look into the export query."],
				['priya', -1, "The export now runs in the background and sends a download link when it's ready. Can you try it on the test environment?"],
			]],
			['New colleague can\'t log in to the portal', 'meridian.victor', 'hannah', -1, 0, 'meridian-portal', [
				['meridian.victor', -1, "Our new planner Sam can't log in. He gets \"invalid credentials\" right after resetting his password."],
			]],
			['Booking form doesn\'t send a confirmation', 'summit.jake', 'mark', 0, 0, null, [
				['summit.jake', 0, "Customers who book a bike online no longer get a confirmation e-mail since this morning."],
			]],
			['Product photos look blurry on phones', 'greenleaf.ava', 'lucas', -2, 20, 'greenleaf-shop', [
				['greenleaf.ava', -2, "On the current shop the product photos look blurry on phones. Will this be better in the new shop?"],
				['lucas', -2, "Yes, the new shop serves sharper images for high resolution screens. For the current shop I'll replace the thumbnails this week."],
			]],
			['Change opening hours for the holidays', 'harborview.grace', 'hannah', -8, 100, null, [
				['harborview.grace', -8, "Could you change the opening hours on the website for the holidays? The list is attached."],
				['hannah', -7, "Done, the new opening hours are online on all three location pages."],
				['harborview.grace', -7, "Great, thank you!"],
			]],
			['Add a second administrator account', 'clearwater.isabel', 'hannah', -4, 100, null, [
				['clearwater.isabel', -4, "Can Pieter also get administrator rights in the test environment?"],
				['hannah', -4, "Pieter now has administrator rights. He'll get an e-mail to set his password."],
			]],
		];
	}

	/**
	 * Kanban board of the project team, with tasks and tickets from above.
	 *
	 * columns: [label, status of the tasks and tickets in it or null, final column, cards]
	 * cards: [entity, title], entity is "Task" or "SupportTicket"
	 */
	public static function kanbanBoard(): array
	{
		return [
			'name' => 'Client projects',
			'columns' => [
				['To do', 'needs-action', false, [
					['Task', 'Test booking flow on iOS and Android'],
					['Task', 'Moodboard and color palette'],
					['Task', 'Prepare go-live checklist'],
				]],
				['In progress', 'in-progress', false, [
					['Task', 'Build location pages'],
					['Task', 'Connect booking form to the practice agenda API'],
					['SupportTicket', 'Product photos look blurry on phones'],
					['Task', 'Map stock system fields for product import'],
				]],
				['Waiting for client', null, false, [
					['Task', 'Collect store opening hours from all twelve stores'],
				]],
				['Done', 'completed', true, [
					['Task', 'Write wireframes for click and collect'],
					['Task', 'Send accessibility report to Brookside'],
				]],
			],
		];
	}

	/**
	 * Notes in the shared team notebook: [title, author, day, content, project or null]
	 */
	public static function notes(): array
	{
		return [
			['Onboarding new developers', 'priya', -60, "<p>Day 1: laptop, accounts and a walk through the office. Day 2: set up the development environment with Docker.</p><ul><li>Read the coding guidelines in the wiki</li><li>Pair with a senior developer on a small ticket</li><li>Join the Monday standup</li></ul>", null],
			['Harborview brand guidelines', 'sofia', -28, "<p>Primary color: deep sea blue. Accent: coral for buttons only. Font: a rounded sans serif for headings.</p><p>Photos: real staff and patients, no stock photos. Tone of voice: calm and reassuring.</p>", 'harborview-web'],
			['Kickoff notes Greenleaf webshop', 'olivia', -15, "<p>Goals: more online orders, click and collect per store, products synced with the stock system every hour.</p><p>Decisions: launch before the spring campaign. Noah approves designs, Ava is the daily contact.</p>", 'greenleaf-shop'],
			['Server maintenance checklist', 'tom', -20, "<ol><li>Announce the window to customers three days ahead</li><li>Check that last night's backups are complete</li><li>Apply updates on the standby node first</li><li>Switch over, update the other node and switch back</li><li>Check the status page and monitoring</li></ol>", null],
			['Ideas for the company outing', 'emily', -5, "<p>Options: canoeing on the lake, an escape room or a cooking workshop. Poll closes Friday.</p>", null],
		];
	}

	/**
	 * Invoices and quotes: [type, customer, contact, project or null, day, status, lines]
	 *
	 * type: invoice or quote. status: paid, open, overdue, draft or sent (quote).
	 * lines: [description, quantity, unit price]
	 *
	 * The monthly invoices of the Meridian support contract are in {@see contract()}.
	 */
	public static function financeDocuments(): array
	{
		$docs = [
			['invoice', 'harborview', 'grace', 'harborview-web', -30, 'paid', [['Deposit website and online booking (30%)', 1, 4200]]],
			['invoice', 'harborview', 'grace', 'harborview-web', -6, 'open', [['Milestone design approved (30%)', 1, 4200]]],
			['invoice', 'brookside', 'laura', 'brookside-audit', -9, 'paid', [['Accessibility audit WCAG 2.2 AA', 1, 2400], ['Template fixes', 16, 85]]],
			['invoice', 'greenleaf', 'noah', 'greenleaf-shop', -14, 'paid', [['Deposit webshop redesign (25%)', 1, 6500]]],
			['invoice', 'summit', 'jake', null, -25, 'overdue', [['Maintenance booking form', 3, 90], ['Hosting first quarter', 1, 180]]],
			['invoice', 'summit', 'jake', null, 0, 'draft', [['Fix confirmation e-mails booking form', 2, 90]]],
			['quote', 'clearwater', 'isabel', 'clearwater-intranet', -8, 'sent', [
				['Inventory and migration plan', 16, 95], ['Migration of mailboxes and files', 40, 95], ['Training for 25 users', 2, 650], ['GroupOffice Online, 25 users, first year', 12, 100],
			]],
		];

		return $docs;
	}

	/**
	 * The monthly support contract of Meridian, invoiced for the last six months. The last invoice is still open.
	 */
	public static function contract(): array
	{
		return [
			'customer' => 'meridian', 'contact' => 'victor', 'months' => 6,
			'description' => 'Support and hosting customer portal',
			'lines' => [['Support and hosting customer portal, monthly', 1, 1250]],
		];
	}

	/**
	 * Files in the project folders: [project, file name, rows, intro]. The first row is the header.
	 *
	 * The extension sets the type: a spreadsheet (.xlsx), CSV (.csv) or a PDF report (.pdf) with the intro above a table
	 * of the rows.
	 */
	public static function files(): array
	{
		$findings = [
			['Page', 'WCAG criterion', 'Finding', 'Severity', 'Status'],
			['Home', '1.4.3 Contrast', 'Grey footer text has too little contrast', 'Medium', 'Fixed'],
			['Catalog search', '2.1.1 Keyboard', 'Filters can\'t be opened with the keyboard', 'High', 'Fixed'],
			['Events', '1.1.1 Non-text content', 'Event images have no alternative text', 'Medium', 'Fixed'],
			['Room booking', '3.3.1 Error identification', 'Form errors only shown in red', 'High', 'Fixed'],
			['All pages', '2.4.11 Focus not obscured', 'Sticky header hides the focused link', 'Low', 'Fixed'],
		];

		return [
			['harborview-web', 'Sitemap and page texts.xlsx', [
				['Page', 'Owner', 'Text status', 'Photos'],
				['Home', 'Grace Whitfield', 'Approved', 'Ready'],
				['Treatments', 'Owen Price', 'In review', 'Ready'],
				['Location Harbor Street', 'Grace Whitfield', 'Approved', 'Ready'],
				['Location Bayside', 'Grace Whitfield', 'Waiting for text', 'Planned'],
				['Location Old Port', 'Grace Whitfield', 'Waiting for text', 'Planned'],
				['Book an appointment', 'Lakeside Digital', 'Approved', 'Not needed'],
				['Contact', 'Lakeside Digital', 'Approved', 'Not needed'],
			]],
			['greenleaf-shop', 'Store opening hours.xlsx', [
				['Store', 'Monday to Friday', 'Saturday', 'Sunday', 'Click and collect'],
				['Bristol Mill Lane', '08:00 - 20:00', '08:00 - 18:00', '10:00 - 16:00', 'Yes'],
				['Bristol Harbourside', '08:00 - 20:00', '09:00 - 18:00', 'Closed', 'Yes'],
				['Bath Abbey Green', '08:30 - 19:00', '09:00 - 18:00', '10:00 - 16:00', 'Yes'],
				['Cardiff Bay', '08:00 - 20:00', '08:00 - 18:00', 'Closed', 'No'],
			]],
			['meridian-portal', 'Shipment export sample.csv', [
				['Container', 'Origin', 'Destination', 'Departure', 'Arrival', 'Status'],
				['MRDU 401233 7', 'Shanghai', 'Rotterdam', '-30', '-2', 'Delivered'],
				['MRDU 401876 1', 'Singapore', 'Rotterdam', '-20', '5', 'At sea'],
				['MRDU 402011 4', 'Rotterdam', 'New York', '-3', '9', 'At sea'],
				['MRDU 402390 8', 'Rotterdam', 'Hamburg', '1', '2', 'Booked'],
			]],
			['brookside-audit', 'Accessibility findings.xlsx', $findings],
			['brookside-audit', 'Accessibility report.pdf', $findings,
				'We tested the website of Brookside Public Library against the Web Content Accessibility Guidelines (WCAG) 2.2, level AA. We checked every page template with a screen reader, with the keyboard only and with automated tests. The table lists what we found. All findings are fixed and tested again, so the website now meets level AA.'],
		];
	}

	/**
	 * E-mails saved with customers and projects: [from, to, day, time, subject, text, project or null]
	 *
	 * from and to: a team member key or a customer contact "org.person"
	 */
	public static function emails(): array
	{
		return [
			['greenleaf.noah', 'olivia', -14, '17:05', 'Thanks for the kickoff', "Hi Olivia,\n\nThanks to you, Sofia and Priya for the kickoff yesterday. We left with a lot of energy.\n\nAva will be your daily contact from now on. I'd like to approve the designs myself, so please plan me in for the presentations.\n\nBest regards,\nNoah Feldman\nHead of marketing, Greenleaf Organic Market", 'greenleaf-shop'],
			['harborview.grace', 'olivia', -9, '10:32', 'Texts for the location pages', "Hi Olivia,\n\nThe texts for the home page and the Harbor Street location are approved. Owen is still reviewing the treatments page.\n\nThe texts for Bayside and Old Port will follow by the end of next week, our managers there are on holiday.\n\nKind regards,\nGrace Whitfield\nPractice manager, Harborview Dental Clinic", 'harborview-web'],
			['brookside.laura', 'sofia', -9, '09:14', 'Re: Accessibility report', "Dear Sofia,\n\nThank you for the clear report and for walking us through it. It's good to see all findings fixed already.\n\nWe'll share the report with the board next month. Could you send us the invoice?\n\nKind regards,\nLaura Chen\nHead librarian, Brookside Public Library", 'brookside-audit'],
			['clearwater.isabel', 'olivia', -7, '14:48', 'Questions about the quote', "Hello Olivia,\n\nWe've read the quote for the intranet and migration. Two questions:\n\n1. Can the migration of the mailboxes be done in one weekend?\n2. Is the training also possible in two shorter sessions, for the people who work part time?\n\nWe'd like to start before the end of the month.\n\nBest regards,\nIsabel Navarro\nOffice manager, Clearwater Architects", 'clearwater-intranet'],
			['olivia', 'clearwater.isabel', -6, '09:20', 'Re: Questions about the quote', "Hello Isabel,\n\n1. Yes, for 25 users one weekend is enough. Tom will make a plan for the migration weekend.\n2. Of course, we'll split the training in two sessions of two hours at no extra cost.\n\nShall we plan a short scope call to go through the planning?\n\nBest regards,\nOlivia Bennett\nProject manager, Lakeside Digital", 'clearwater-intranet'],
			['meridian.victor', 'daniel', -4, '11:02', 'Support contract renewal', "Hi Daniel,\n\nOur support contract for the customer portal ends next month. We're happy with the service and want to renew it, but we'd like to add a response time for urgent issues outside office hours.\n\nCan we discuss this next week?\n\nRegards,\nVictor Hale\nIT manager, Meridian Logistics", 'meridian-portal'],
			['greenleaf.ava', 'sofia', -1, '16:40', 'Feedback on the wireframes', "Hi Sofia,\n\nThanks for the session today. Our feedback on the wireframes:\n\n- Click and collect should also show the stock per store\n- The store selector is great, keep it\n- Can the filters on the product page be on the left on desktop?\n\nNoah agrees, so you can start on the visual design.\n\nCheers,\nAva Lim\nE-commerce coordinator, Greenleaf Organic Market", 'greenleaf-shop'],
			['summit.jake', 'hannah', 0, '08:12', 'Booking confirmations not arriving', "Hi Hannah,\n\nSince this morning customers who book a bike online don't get a confirmation e-mail. Three customers called us already.\n\nCan you have a look as soon as possible? The summer bookings are coming in.\n\nThanks,\nJake Morrison\nSummit Bike Rentals", null],
		];
	}

	/**
	 * The MIME message of an e-mail of emails(), with its date moved along with the calendar
	 *
	 * The Message-ID is fixed per e-mail, so a copy in a mailbox and the copy saved with a customer are the same
	 * message.
	 *
	 * @param int $index Index in emails()
	 */
	public static function emailMime(int $index): string
	{
		[$from, $to, $day, $time, $subject, $text] = self::emails()[$index];

		return "From: " . self::emailAddress($from) . "\r\n"
			. "To: " . self::emailAddress($to) . "\r\n"
			. "Subject: " . $subject . "\r\n"
			. "Date: " . self::day($day, $time)->format(DATE_RFC2822) . "\r\n"
			. "Message-ID: <demo-" . ($index + 1) . "@" . self::DOMAIN . ">\r\n"
			. "MIME-Version: 1.0\r\n"
			. "Content-Type: text/plain; charset=UTF-8\r\n"
			. "Content-Transfer-Encoding: 8bit\r\n\r\n"
			. str_replace("\n", "\r\n", $text) . "\r\n";
	}

	/**
	 * Name and address for a message header, e.g. "Olivia Bennett" <olivia@lakeside.example>
	 *
	 * @param string $key team member key or customer contact "org.person"
	 */
	private static function emailAddress(string $key): string
	{
		if (str_contains($key, '.')) {
			[$org, $person] = explode('.', $key);
			$o = $org == 'supplier' ? self::supplier() : self::customers()[$org];
			[$firstName, $lastName] = $o['contacts'][$person];
			// Like the contacts of the addressbook demo
			return '"' . $firstName . ' ' . $lastName . '" <' . strtolower($firstName) . '@' . $o['domain'] . '>';
		}
		[$username, $displayName] = self::team()[$key];
		return '"' . $displayName . '" <' . self::email($username) . '>';
	}

	/**
	 * Today at the given time, moved by a number of working days.
	 *
	 * @param int $workdays Working days from today, negative for the past
	 * @param string $time "HH:MM"
	 */
	public static function day(int $workdays, string $time = '00:00', ?DateTimeZone $tz = null): DateTime
	{
		$tz = $tz ?? self::timeZone();
		$date = new DateTime('today', $tz);

		// On a weekend, count from the next Monday so the current week view is full
		while ((int)$date->format('N') > 5) {
			$date->add(new DateInterval('P1D'));
		}

		$step = $workdays < 0 ? -1 : 1;
		for ($i = 0; $i < abs($workdays); $i++) {
			do {
				$date->modify(($step > 0 ? '+' : '-') . '1 day');
			} while ((int)$date->format('N') > 5);
		}

		[$h, $m] = explode(':', $time);
		$date->setTime((int)$h, (int)$m);
		return $date;
	}

	/**
	 * All working days in a range of working days relative to today: [from, until)
	 *
	 * @return DateTime[]
	 */
	public static function workdays(int $from, int $until): array
	{
		$days = [];
		for ($d = $from; $d < $until; $d++) {
			$days[] = self::day($d);
		}
		return $days;
	}

	/**
	 * Supplier of the hosting and licenses we resell, used by the catalog
	 */
	/**
	 * Lakeside Digital itself: the organization of the business, printed on quotes and invoices. The bank details and
	 * numbers are made up.
	 */
	public static function company(): array
	{
		return [
			'name' => self::COMPANY,
			'domain' => self::DOMAIN,
			'phone' => '+31 30 555 0100',
			'street' => self::STREET, 'zip' => '3584 AB', 'city' => 'Utrecht', 'state' => '', 'country' => 'NL',
			'notes' => 'Our own company. Its address and bank details are printed on quotes and invoices.',
			'details' => [
				'nameBank' => 'Demo Bank',
				'IBAN' => 'NL00 DEMO 0123 4567 89',
				'BIC' => 'DEMONL2U',
				'vatNo' => 'NL000000000B01',
				'registrationNumber' => '00000000',
			],
			'contacts' => [],
		];
	}

	/**
	 * The Lakeside Digital logo, for the PDF templates of quotes and invoices
	 */
	public static function logo(): \go\core\fs\Blob
	{
		$blob = \go\core\fs\Blob::fromFile(new \go\core\fs\File(__DIR__ . '/lakeside-digital-logo.png'));
		if ($blob->isNew() && !$blob->save()) {
			throw new \go\core\orm\exception\SaveException($blob);
		}
		return $blob;
	}

	/**
	 * Puts the logo at the bottom of e-mail templates, under the signature, as an inline image so it's embedded in the
	 * e-mail. Running it again changes nothing. A logo that an earlier version put at the top is moved down.
	 *
	 * @param iterable<\go\core\model\EmailTemplate> $templates
	 */
	public static function logoInEmailTemplates(iterable $templates): void
	{
		$logo = self::logo();
		$html = '<p><img src="' . \go\core\fs\Blob::url($logo->id) . '" alt="' . self::COMPANY . '" width="260" height="90" /></p>';
		foreach ($templates as $template) {
			$hasAttachment = false;
			foreach ($template->attachments as $attachment) {
				$hasAttachment = $hasAttachment || $attachment->blobId == $logo->id;
			}
			$body = preg_replace('~<p><img [^>]*' . $logo->id . '[^>]*></p>~', '', $template->body);
			if ($hasAttachment && str_ends_with($template->body, $html)) {
				continue;
			}
			if (!$hasAttachment) {
				$template->attachments[] = (new \go\core\model\EmailTemplateAttachment($template))
					->setValues(['blobId' => $logo->id, 'name' => 'lakeside-digital-logo.png', 'inline' => true]);
			}
			$template->body = rtrim($body) . "\n" . $html;
			if (!$template->save()) {
				throw new \go\core\orm\exception\SaveException($template);
			}
		}
	}

	/**
	 * Puts the logo under the signature of the "Default" template of the e-mail module, when it's still the template
	 * the installer made. That template is a whole e-mail message, so the logo is embedded in it.
	 */
	public static function logoInDefaultEmailTemplate(): void
	{
		if (!\go\core\model\Module::isInstalled('legacy', 'email')) {
			return;
		}
		$template = \GO\Base\Model\Template::model()->findSingleByAttributes(
			['user_id' => 1, 'type' => \GO\Base\Model\Template::TYPE_EMAIL, 'name' => go()->t("Default")]);
		if (!$template || !str_contains($template->content, '{user:displayName}<br />')
			|| str_contains($template->content, 'lakeside-digital-logo.png')) {
			return;
		}

		$message = new \GO\Base\Mail\Message();
		$cid = $message->embed(\go\core\mail\Attachment::fromBlob(self::logo())->setFilename('lakeside-digital-logo.png'));
		$message->setHtmlAlternateBody('Hi<gotpl if="contact:firstName"> {contact:firstName},</gotpl><br />
<br />
{body}<br />
<br />
' . go()->t("Best regards") . '<br />
<br />
<br />
{user:displayName}<br />
' . self::COMPANY . '<br />
<br />
<img src="' . $cid . '" alt="' . self::COMPANY . '" width="260" height="90" /><br />');
		$template->content = $message->toString();
		if (!$template->save(true)) {
			throw new \Exception('Could not save the default e-mail template');
		}
	}

	public static function supplier(): array
	{
		return [
			'name' => 'Cloudberry Hosting',
			'domain' => 'cloudberryhosting.example',
			'phone' => '+31 20 555 0300',
			'street' => 'Keizersgracht 300', 'zip' => '1016 EZ', 'city' => 'Amsterdam', 'state' => '', 'country' => 'NL',
			'notes' => 'Our hosting provider. Data center in Amsterdam.',
			'contacts' => [
				'ella' => ['Ella', 'Visser', 'Account manager', '+31 20 555 0301'],
			],
		];
	}

	/**
	 * Articles in the catalog: [number, name, description, price, cost]
	 */
	public static function articles(): array
	{
		return [
			['100001', 'Development hour', 'Design and development work per hour', 95, 50],
			['100002', 'Support hour', 'Support and small changes per hour', 85, 40],
			['100003', 'Website hosting Basic', 'Managed hosting per month, 10 GB, daily backups', 45, 15],
			['100004', 'Website hosting Business', 'Managed hosting per month, 50 GB, staging environment and daily backups', 120, 40],
			['100005', 'SSL certificate', 'Domain validated SSL certificate per year', 60, 20],
			['100006', 'Domain name', 'Registration of a domain name per year', 15, 8],
			['100007', 'Training session', 'Half-day training at your office for up to 8 people', 650, 200],
		];
	}

	private static ?\Faker\Generator $faker = null;

	/**
	 * Only for filler text that doesn't matter for the story
	 */
	public static function faker(): \Faker\Generator
	{
		return self::$faker ?? (self::$faker = \Faker\Factory::create());
	}

	/**
	 * Find a team member by key, e.g. "olivia". Creates the team when it doesn't exist yet.
	 */
	public static function user(string $key): \go\core\model\User
	{
		$username = self::team()[$key][0];
		$user = \go\core\model\User::find()->where('username', '=', $username)->single();
		if (!$user) {
			go()->demo(self::faker());
			$user = \go\core\model\User::find()->where('username', '=', $username)->single();
		}
		return $user;
	}

	public static function userId(string $key): int
	{
		return self::user($key)->id;
	}

	/**
	 * Find a customer organization by key, e.g. "harborview"
	 */
	public static function organization(string $key): \go\modules\community\addressbook\model\Contact
	{
		$name = match ($key) {
			'supplier' => self::supplier()['name'],
			'company' => self::COMPANY,
			default => self::customers()[$key]['name'],
		};
		return self::findContact(['name' => $name, 'isOrganization' => true]);
	}

	/**
	 * Find a customer contact person by "organization.person", e.g. "harborview.grace"
	 */
	public static function person(string $key): \go\modules\community\addressbook\model\Contact
	{
		[$org, $person] = explode('.', $key);
		$c = $org == 'supplier' ? self::supplier()['contacts'][$person] : self::customers()[$org]['contacts'][$person];
		return self::findContact(['firstName' => $c[0], 'lastName' => $c[1], 'isOrganization' => false]);
	}

	private static function findContact(array $where): \go\modules\community\addressbook\model\Contact
	{
		$cls = \go\modules\community\addressbook\model\Contact::class;
		$contact = $cls::find()->where($where)->single();
		if (!$contact) {
			\go\modules\community\addressbook\Module::get()->demo(self::faker());
			$contact = $cls::find()->where($where)->single();
		}
		return $contact;
	}

	/**
	 * Find a project by key, e.g. "harborview-web". Returns null when the projects module isn't installed.
	 */
	public static function project(?string $key): ?\go\modules\business\projects3\model\Project3
	{
		if (!isset($key) || !\go\core\model\Module::isInstalled('business', 'projects3')) {
			return null;
		}
		$cls = \go\modules\business\projects3\model\Project3::class;
		$name = self::projects()[$key]['name'];
		$project = $cls::find()->where('name', '=', $name)->single();
		if (!$project) {
			\go\modules\business\projects3\Module::get()->demo(self::faker());
			$project = $cls::find()->where('name', '=', $name)->single();
		}
		return $project;
	}

	/**
	 * Person to show as the author of a message: a team member key or a customer contact "org.person"
	 *
	 * @return string|int user id or principal id "Contact:<id>"
	 */
	public static function principal(string $key)
	{
		if (str_contains($key, '.')) {
			return 'Contact:' . self::person($key)->id;
		}
		return self::userId($key);
	}

	/**
	 * Create a link when both sides exist
	 */
	public static function link($a, $b, ?string $description = null): void
	{
		if ($a && $b) {
			\go\core\model\Link::create($a, $b, $description, true);
		}
	}

	/**
	 * The default business, named after the demo company
	 */
	public static function business(): \go\modules\business\business\model\Business
	{
		$business = \go\modules\business\business\model\Business::find()->single();
		if ($business->name != self::COMPANY) {
			$business->name = self::COMPANY;
			if (!$business->save()) {
				throw new \go\core\orm\exception\SaveException($business);
			}
		}
		// Its organization has the address and bank details that are printed on quotes and invoices
		if (empty($business->contactId)) {
			$business->contactId = self::organization('company')->id;
			if (!$business->save()) {
				throw new \go\core\orm\exception\SaveException($business);
			}
		}
		// The team needs to read the business for finance, projects and booking hours
		if (($business->getAcl()[\go\core\model\Group::ID_INTERNAL] ?? 0) < \go\core\model\Acl::LEVEL_READ) {
			self::shareWithTeam($business, \go\core\model\Acl::LEVEL_READ);
		}
		return $business;
	}

	/**
	 * Numbers the sales invoices in the order of their date. The demo creates them in another order: the
	 * invoices of the support contract come last.
	 */
	public static function renumberInvoices(): void
	{
		$bookIds = \go\modules\business\finance\model\FinanceBook::find()->selectSingleValue('id')
			->where('type', '=', \go\modules\business\finance\model\FinanceBook::TYPE_SALES_INVOICE)->all();
		$db = go()->getDbConnection();
		foreach ($bookIds as $bookId) {
			$docs = $db->select('id, number')->from('business_finance_document')
				->where('bookId', '=', $bookId)->andWhere('number', '!=', null)
				->orderBy(['date' => 'ASC', 'id' => 'ASC'])->all();
			$numbers = array_column($docs, 'number');
			sort($numbers);
			// Two steps, so a number is never used twice at the same time
			foreach ($docs as $doc) {
				$db->update('business_finance_document', ['number' => 'tmp-' . $doc['id']], ['id' => $doc['id']])->execute();
			}
			foreach ($docs as $i => $doc) {
				$db->update('business_finance_document', ['number' => $numbers[$i]], ['id' => $doc['id']])->execute();
				$db->update('business_finance_payment', ['description' => $numbers[$i]], ['documentId' => $doc['id']])->execute();
			}
		}
	}

	/**
	 * Gives the team (the Internal group) read access to the business modules the scenario uses, when they don't
	 * have access yet. Only these: other modules, like the ones for administrators, keep their permissions.
	 */
	public static function grantModuleAccess(): void
	{
		$names = ['business', 'catalog', 'contracts', 'finance', 'kanban', 'mcp', 'projects3', 'registration', 'support'];
		foreach (\go\core\model\Module::find()->where(['package' => 'business', 'name' => $names]) as $module) {
			if (isset($module->permissions[\go\core\model\Group::ID_INTERNAL])
				|| isset($module->permissions[\go\core\model\Group::ID_EVERYONE])) {
				continue;
			}
			$module->permissions[\go\core\model\Group::ID_INTERNAL] = (new \go\core\model\Permission($module))
				->setRights(['mayRead' => true]);
			if (!$module->save()) {
				throw new \go\core\orm\exception\SaveException($module);
			}
		}
	}

	/**
	 * Shares a list or book with the whole team
	 *
	 * @param \go\core\acl\model\AclOwnerEntity $entity
	 */
	public static function shareWithTeam($entity, int $level = \go\core\model\Acl::LEVEL_WRITE): void
	{
		$entity->setAcl([\go\core\model\Group::ID_INTERNAL => $level]);
		if (!$entity->save()) {
			throw new \go\core\orm\exception\SaveException($entity);
		}
	}

	/**
	 * Sets per user properties, like "isSubscribed", of a list or calendar for team members. These properties
	 * belong to the user that is logged in, so they're set as that user.
	 *
	 * @param class-string<\go\core\orm\Entity> $cls
	 * @param string[] $members team member keys, all when empty
	 */
	public static function setForTeam(string $cls, int $id, array $values, array $members = []): void
	{
		$state = go()->getAuthState();
		try {
			foreach ($members ?: array_keys(self::team()) as $key) {
				go()->setAuthState(new \go\core\auth\TemporaryState(self::userId($key)));
				$entity = $cls::findById($id);
				if (!$entity) {
					continue;
				}
				$entity->setValues($values);
				if (!$entity->save()) {
					throw new \go\core\orm\exception\SaveException($entity);
				}
			}
		} finally {
			go()->setAuthState($state);
		}
	}

	public static function timeZone(): DateTimeZone
	{
		return new DateTimeZone(go()->getSettings()->defaultTimezone ?: 'Europe/Amsterdam');
	}

	public static function email(string $username): string
	{
		return ($username == 'demo' ? 'olivia' : $username) . '@' . self::DOMAIN;
	}
}
