<?php
return [
	'name' => 'Calendar',
	'description' => 'A powerful scheduling calendar for teams and individuals. It helps you organize events, manage availability, and coordinate with others in real-time. With support for recurring events, shared calendars, and automatic invite handling, it simplifies planning across time zones and organizations. The fast, modern web interface offers multiple views to give you full control over tracking personal appointments or managing team schedules. Smart filters and custom views make navigating busy calendars easy.',
	'CalendarEvent' => 'Event',
	'Show event in category color' => 'Show event in category color',
	'Only when one calendar is selected and the event has one category' => 'Only when one calendar is selected and the event has one category',
	'Print week and workweek in a grid with hours' => 'Print week and workweek in a grid with hours',
	'Use the notifications of the creator' => 'Use the notifications of the creator',
	'Get the notifications that the creator set on an event instead of your default notifications' => 'Get the notifications that the creator set on an event instead of your default notifications',


	'mayChangeCalendars'=> 'Create/Delete Calendars',
	'mayChangeCategories' => 'Change Categories',
	'mayChangeResources' => 'Change Resource',
	'mayChangeViews' => 'Change Views',
	'mayChangeOrganizer' => 'Change Organizer',

	'newScheduleTitle' => 'Do you want to invite the participants?',
	'newScheduleText' => 'You have created an event with participants. By saving this even an invite will be sent to notify the participants.',

	'updateScheduleTitle' => 'Do you want to send an update to the participants?',
	'updateScheduleText' => 'You have made changes to an event with participants. By saving this event an update will be sent to notify them of these changes',

	'cancelScheduleTitle' => 'Do you want to delete the event and notify the participants?',
	'cancelScheduleText' => 'If you delete this event, the participants will be notified that the event is cancelled',

	'deleteScheduleTitle' => 'Do you want to delete the event and notify the organizer?',
	'deleteScheduleText' => 'If you delete this event, the organizer will be notified that you will not participate',

	'statusScheduleTitle' => 'Do you want to notify the organizer?',
	'statusScheduleText' => 'You have changed your participation status, the organizer will be notified about your participation.',

	'replyImipBody' => [
		'needs-action' => '{name} didn\'t decide for "{title}" {date} yet.',
		'accepted' => '{name} accepted event "{title}" {date}',
		'declined' => '{name} declined event "{title}" {date}',
		'tentative' => '{name} is tentative about event "{title}" {date}',
	],
	'replyPageMessage' => [
		'accepted' => 'You have accepted the event',
		'declined' => 'You have declined the event',
		'tentative' => 'You are tentative about the event',
	],
	'This event already exists. Open it in your calendar to respond to it.' => 'This event already exists. Open it in your calendar to respond to it.',
	'Only events from the first day of last month onward are published' => 'Only events from the first day of last month onward are published',
	'Public URL' => 'Public URL',
	'Enable birthday calendar' => 'Enable birthday calendar',
	'Starts {diff} ({startTime})' => 'Starts {diff} ({startTime})',
	'Started {diff} ({startTime})' => 'Started {diff} ({startTime})',
	'Started: {date}' => 'Started: {date}',
];