<?php

use go\core\fs\File;

if (!function_exists('tz_convert')) {
	function tz_convert($input, $tz) {
		if(!isset($input)) {
			return $input;
		}
		$datetime = new DateTime($input, new DateTimeZone("UTC")); // tz during upgrade is UTC
		if(!empty($tz))
			$datetime->setTimezone(new DateTimeZone($tz));
		return $datetime;
	}
}

// TODO: Remove extension module for old calendar: categoryfilter, 2weekview, caltimetracking, jitsi, defaultcalendaracl, external calendar poll,

$updates['202402221543'][] = function() {
	\go\core\db\Utils::runSQLFile(\GO()->getEnvironment()->getInstallFolder()->getFile("go/modules/community/calendar/install/migrate.sql"));
};

$updates['202402221543'][] = function(){ // insert excluded event overrides
	$stmt = go()->getDbConnection()->query("SELECT event_id, FROM_UNIXTIME(time) as recurrenceId, ce.timeZone FROM cal_exceptions e JOIN calendar_event ce ON ce.eventId = e.event_id WHERE exception_event_id=0");
	$insertExcludeStmt = go()->getDbConnection()->getPDO()->prepare("INSERT IGNORE INTO calendar_recurrence_override (fk, recurrenceId, patch) VALUES (?,?,?)");

	while($row = $stmt->fetch()) {
		$id = tz_convert($row['recurrenceId'],$row['timeZone'])->format('Y-m-d H:i:s');
		$insertExcludeStmt->execute([$row['event_id'],$id,'{"excluded":true}']);
	}
};

$updates['202402221543'][] = function(){ // insert event overrides

	$stmt = go()->getDbConnection()->query("SELECT e.id,FROM_UNIXTIME(e.start_time) as start_time, e.end_time, e.name, e.location, e.description, e.status, e.private,e.exception_for_event_id,FROM_UNIXTIME(ex.time) as recurrence_id 
		FROM cal_events e  JOIN cal_exceptions ex ON ex.exception_event_id = e.id WHERE exception_for_event_id != 0 ORDER BY exception_for_event_id;");
	$participantsStmt = go()->getDbConnection()->getPDO()->prepare("SELECT * FROM cal_participants WHERE event_id = ?");
	$mainEventStmt = go()->getDbConnection()->getPDO()->prepare("SELECT id,FROM_UNIXTIME(start_time) as start_time, end_time, name, location, description, status, private, timezone FROM cal_events WHERE id = ?");
	$insertPatchStmt = go()->getDbConnection()->getPDO()->prepare("INSERT IGNORE INTO calendar_recurrence_override (fk, recurrenceId, patch) VALUES (?,?,?)");

	while($row = $stmt->fetch()) { // for each exception
		$mainEventStmt->execute([$row['exception_for_event_id']]);
		$event = $mainEventStmt->fetch(); // grab main event
		if(empty($event))
			continue; // skip
		$diff = array_diff_assoc($row, $event);
		// props: start, end, name, description, location, busy, status, private
		$patch = (object)[];
		if(!empty($diff['start_time'])) {
			$diffStart = tz_convert($diff['start_time'], $event['timezone']);
			$patch->start = $diffStart->format('Y-m-d\TH:i:s');
		}
		if(!empty($diff['end_time'])) {
			$end = new DateTime('@'.$diff['end_time']);
			$start = new DateTime(!empty($diff['start_time']) ? $diff['start_time'] : $row['start_time'], new DateTimeZone("UTC"));
			// start and end are in the same time zone.
			$timeDiff = $end->diff($start);
			$patch->duration = \go\core\util\DateTime::intervalToISO($timeDiff);
		}
		if(!empty($diff['name'])) {
			$patch->title = $diff['name'];
		}
		if(!empty($diff['location'])) {
			$patch->location = $diff['location'];
		}
		if(!empty($diff['description'])) {
			$patch->description = $diff['description'];
		}
//		if(!empty($diff['busy'])) { // wasn't per-user in old database
//			$patch->freeBusyStatus = $diff['busy']==1? 'busy':'free';
//		}
		if(!empty($diff['status'])) {
			$patch->status = strtolower($diff['status']);
		}
		$participantsStmt->execute([$row['id']]);
		$exParticipants = $participantsStmt->fetchAll();
		if(count($exParticipants) > 1) {
			$participants = [];
			foreach($exParticipants as $i => $p) {
				$roles = [];
				if($p['role']=='REQ-PARTICIPANT'){
					$roles['attendee']=true;
				}
				if($p['is_organizer']) {
					$roles['owner'] = true;
				}
				$participants[$p['user_id'] ? $p['user_id'] : $p['id']] = (object)[
					'name' => $p['name'],
					'kind' => 'individual',
					'email' => $p['email'],
					'roles' => $roles,
					'participationStatus' => strtolower($p['status'])
				];
			}

			$patch->participants = (object) $participants;
		}

		// in some rare cases the recurrence_id is null.
		if(empty($row['recurrence_id'])) {
			continue;
		}

		// add patch to calendar_recurrence_override
		$recurrenceId = tz_convert($row['recurrence_id'],$event['timezone'])->format('Y-m-d H:i:s');
		$insertPatchStmt->execute([$event['id'],$recurrenceId, json_encode($patch)]);
	}
};

$updates['202402221543'][] = function(){ // migrate recurrence rules and fix lastOccurrence and firstOccurrence

	$stmt = go()->getDbConnection()->query("SELECT eventId, recurrenceRule,`start`,`timeZone`,`duration`,`showWithoutTime` FROM calendar_event WHERE recurrenceRule IS NOT NULL AND recurrenceRule != ''");

	while($row = $stmt->fetch()) {

		if($row['recurrenceRule'][0] == '{')
			continue; // already done
		$tz = $row['timeZone'] ? new DateTimeZone($row['timeZone']) : null;


		$start = new DateTime($row["start"], $tz);
		try {
			$rrule = \go\core\util\Recurrence::fromString($row['recurrenceRule'], $start);

			$recurrenceRule = json_encode($rrule->toArray($row['showWithoutTime']));
			$data = ['recurrenceRule' => $recurrenceRule];
			if(isset($rrule->until)) {
				$data['lastOccurrence'] = clone $rrule->until;
			} else if(isset($rrule->count)) {
				$lastOccurrence = clone $start;
				$it = new \Sabre\VObject\Recur\RRuleIterator($row['recurrenceRule'], $start);
				$maxDate = new \DateTime('2058-01-01');
				while ($it->valid() && $lastOccurrence < $maxDate) {
					$lastOccurrence = $it->current(); // will clone :(
					$it->next();
				}
				$data['lastOccurrence'] = $lastOccurrence;
			} else {
				$data['lastOccurrence'] = null;
			}
			// check max exception vs currentEnd if not null
			if($data['lastOccurrence'] !== null) {
				$lastEx = go()->getDbConnection()->query("SELECT FROM_UNIXTIME(MAX(`start_time`)) FROM cal_events WHERE exception_for_event_id = " . $row['eventId'])->fetchColumn();
				if(!empty($lastEx)) {
					$dt = tz_convert($lastEx, $row['timeZone']);
					if ($dt > $data['lastOccurrence']) {
						$data['lastOccurrence'] = $dt;
					}
				}
				$data['lastOccurrence']->add(new \DateInterval($row['duration']));
			}
			// check min exception vs start
			$firstEx = go()->getDbConnection()->query("SELECT FROM_UNIXTIME(MIN(`start_time`)) FROM cal_events WHERE exception_for_event_id = ".$row['eventId'])->fetchColumn();
			if(!empty($firstEx)) {
				$dt = tz_convert($firstEx, $row['timeZone']);
				if($dt < $start) {
					$data['firstOccurrence'] = $dt;
				}
			}
		} catch(Exception $e) {
			echo "Remove invalid RRULE for event:".$row['eventId'].": " . $e->getMessage() ."\n";
			$data = ['recurrenceRule' => null];
		}

		go()->getDbConnection()->updateIgnore('calendar_event', $data, ['eventId' => $row['eventId']])->execute();

	}
};

//delete empty event folders
$updates['202403121146'][] = function() {
	if(go()->getModule(null, "files")) {
		go()->getDbConnection()->exec("DELETE f FROM fs_folders f
	LEFT JOIN fs_files fi ON fi.folder_id = f.id
	LEFT JOIN fs_folders ff ON ff.parent_id = f.id
	WHERE 
		 fi.folder_id IS NULL 
		 AND ff.parent_id IS NULL
		 AND f.id IN (SELECT files_folder_id FROM cal_events);");

		go()->getDbConnection()->exec("UPDATE cal_events e 
   LEFT JOIN fs_folders f on e.files_folder_Id = f.id
   SET files_folder_id = 0
   WHERE e.files_folder_id != 0 AND f.id IS NULL");


		$pdo = go()->getDbConnection()->getPDO();
		$stmt = go()->getDbConnection()->query("SELECT e.id, FROM_UNIXTIME(e.start_time, '%Y') as year, e.name, cal.name as calendarName, e.files_folder_id FROM cal_events e JOIN cal_calendars cal ON calendar_id = cal.id  WHERE e.files_folder_id != 0;");
		$filesStmt = $pdo->prepare("SELECT id, name FROM fs_files WHERE folder_id = ?");
		$foldersStmt = $pdo->prepare("SELECT id, name FROM fs_folders WHERE parent_id = ?");
		$insertLinkStmt = $pdo->prepare("INSERT INTO calendar_event_link (eventId, title, contentType,size,rel,blobId) VALUES (?, ?, ?, ?, 'enclosure', ?)");
		function buildFilesPath($calendarName, $yearOfStartTime, $title, $id)
		{

			return 'calendar/' . File::stripInvalidChars($calendarName) . '/' . $yearOfStartTime . '/' . File::stripInvalidChars($title) . ' (' . $id . ')';
		}

		function insertFolder($row, $folderId, $path, PDOStatement $filesStmt, $foldersStmt, $insertLinkStmt)
		{
			$filesStmt->bindValue(1, $folderId);
			$filesStmt->execute();
			foreach ($filesStmt as $fileRow) {
				$file = new File($path . '/' . $fileRow['name']);
				if (!$file->exists()) continue; // skip missing file. TODO: text with files
				$blob = \go\core\fs\Blob::fromFile($file, true);
				if ($blob->save()) {
					$insertLinkStmt->execute([$row['id'], $file->getName(), $file->getContentType(), $file->getSize(), $blob->id]);
				}
			}
			$foldersStmt->bindValue(1, $folderId);
			$foldersStmt->execute();
			foreach ($foldersStmt as $folderRow) {
				insertFolder($row, $folderRow['id'], $path . '/' . $folderRow['name'], $filesStmt, $foldersStmt, $insertLinkStmt);
			}
		}

		;

		while ($row = $stmt->fetch()) {
			$path = GO::config()->file_storage_path . buildFilesPath($row['calendarName'], $row['year'], $row['name'], $row['id']);
			insertFolder($row, $row['files_folder_id'], $path, $filesStmt, $foldersStmt, $insertLinkStmt);
		}

		unset($insertFolder, $filesStmt, $foldersStmt, $insertLinkStmt, $pdo, $stmt);
	}
};

// unset files id of event with folders that no longer exist
$updates['202403121146'][] = ""; // empty by reason
$updates['202403121146'][] = "";


$updates['202404071212'][] = "update core_entity set clientName = 'CalendarCategory' where name = 'Category' and moduleId = (select id from core_module where name ='calendar' and package='community')";



$updates['202404071212'][] = function() {

	// fix timezones
	$stmt = go()->getDbConnection()->query("SELECT eventId, `start`,`timeZone`,`lastOccurrence` FROM calendar_event WHERE timeZone IS NOT null");

	while($row = $stmt->fetch()) {

		try {
			$data = [
				'start' => tz_convert($row['start'], $row['timeZone']),
				'lastOccurrence' => tz_convert($row['lastOccurrence'], $row['timeZone'])
			];

			go()->getDbConnection()->updateIgnore('calendar_event', $data, ['eventId' => $row['eventId']])->execute();
		}catch(Exception $e) {
			echo "Exception: " . $e->getMessage() ."\n";
		}
	}
//	exit();
};

// after timezone conversion make all full day event floating-time
$updates['202404071212'][] = "UPDATE calendar_event SET timeZone = NULL WHERE showWithoutTime = 1;";
// remove orphan categories
$updates['202502261353'][] = "DELETE cat FROM calendar_category cat LEFT JOIN calendar_calendar c on c.id = cat.calendarId WHERE cat.calendarId IS NOT NULL AND c.id IS NULL;";
// fix: set duration at 1 hour if duration is negative
$updates['202503101510'][] = "UPDATE calendar_event SET duration = 'PT1H' WHERE duration LIKE 'PT-%';";
$updates['202503111342'][] = function(){
	\go\modules\community\calendar\cron\ScanEmailForInvites::install("*/5 * * * *", true);
};

$updates['202503131043'][] = "UPDATE IGNORE core_link l
	JOIN core_entity et ON et.id = l.fromEntityTypeId
	JOIN calendar_calendar_event e on e.eventId = l.fromId AND et.name = 'CalendarEvent'
	SET l.fromId = e.id;";

$updates['202503131043'][] = "UPDATE IGNORE core_link l
	JOIN core_entity et ON et.id = l.toEntityTypeId
	JOIN calendar_calendar_event e on e.eventId = l.toId AND et.name = 'CalendarEvent'
	SET l.toId = e.id;";
// new migrations will update the alerts. Others will have dismissed those in the last 3 months.
$updates['202504070955'][] = "UPDATE IGNORE core_alert a
	JOIN core_entity et ON et.id = a.entityTypeId
	JOIN calendar_calendar_event e on e.eventId = a.entityId AND et.name = 'CalendarEvent'
	SET a.entityId = e.id;";

$updates['202504071345'][] = "ALTER TABLE `calendar_event` CHANGE COLUMN `location` `location` TEXT NULL;";
// replace existing resource into core_participants
$updates['202504150919'][] = 'REPLACE INTO core_principal (id, name, email, type, description, timeZone, entityTypeId, entityId, aclId)
SELECT concat("Calendar:", c.id), c.name, u.email, "resource", IFNULL(c.description, ""), c.timeZone, (select id from core_entity where name="Calendar"),  c.id, c.aclId from calendar_calendar c
  JOIN calendar_resource_group rg ON c.groupId = rg.id
  JOIN core_user u ON u.id = rg.defaultOwnerId 
  WHERE c.groupId IS NOT NULL AND rg.defaultOwnerId IS NOT NULL;';
// set the participant id to the user id if the participant is an existing groupoffice user
$updates["202504150959"][] = "UPDATE calendar_participant p INNER JOIN core_user u ON u.email = p.email COLLATE utf8mb4_unicode_ci AND p.id != u.id SET p.id = u.id WHERE kind = 'individual';";

$updates["202505011057"][] = "DELETE `a`
FROM `calendar_calendar_event` AS `a`, `calendar_calendar_event` AS `b`
WHERE `a`.`id` < `b`.`id`
    AND `a`.`eventId` <=> `b`.`eventId`
    AND `a`.`calendarId` <=> `b`.`calendarId`;";
$updates["202505011057"][] = "ALTER TABLE `calendar_calendar_event` ADD UNIQUE INDEX `event_once_per_calendar` (`eventId` ASC, `calendarId` ASC);";

$updates["202505061137"][] = "ALTER TABLE `calendar_event` ADD INDEX `fk_calendar_event_uid_index` (`uid` ASC);";
$updates["202505071158"][] = "ALTER TABLE `calendar_calendar` ADD COLUMN `webcalUri` VARCHAR(512) NULL DEFAULT NULL AFTER `timeZone`;";

$updates["202506061051"][] = "alter table calendar_calendar_user
    alter column includeInAvailability set default 'none';";


$updates["202506121207"][] = "alter table `calendar_preferences` add column showTooltips	TINYINT(1)  DEFAULT 1 NOT NULL AFTER holidaysAreVisible;";


$updates['202506130832'][] = "CREATE TABLE IF NOT EXISTS calendar_schedule_object (
                                   id INT(11) UNSIGNED NOT NULL PRIMARY KEY AUTO_INCREMENT,
                                   principaluri VARBINARY(255),
                                   calendardata MEDIUMBLOB,
                                   uri VARBINARY(200),
                                   lastmodified INT(11) UNSIGNED,
                                   etag VARBINARY(32),
                                   size INT(11) UNSIGNED NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;";

$updates["202507221653"][] = "alter table `calendar_preferences` add column weekViewGridSize	INT DEFAULT 8 NOT NULL AFTER weekViewGridSnap;";

$updates["202508111058"][] = "update calendar_event set uri = REPLACE(REPLACE(REPLACE(uri, '/', '_'), '+', '-'), '=', '.');";

$updates["202508191124"][] = "alter table calendar_calendar_user add column syncToDevice tinyint default 0 not null after `timeZone`";

$updates["202508211118"][] = "update ignore calendar_participant p inner join core_user u on u.email = p.email set p.id = u.id;";
$updates["202508211118"][] = "update calendar_preferences set defaultCalendarId=null where defaultCalendarId not in (select id from calendar_calendar);";

$updates["202508211118"][] = "alter table calendar_preferences
    add constraint calendar_preferences_calendar_calendar_id_fk
        foreign key (defaultCalendarId) references calendar_calendar (id)
            on delete set null;";


$updates["202508211118"][] = function() {
	$overrides = go()->getDbConnection()->select ()
		->from("calendar_recurrence_override")
		->where("patch", "like", '%participants%');

	foreach($overrides as $o) {
		$patch = json_decode($o['patch']);
		if(!isset($patch->participants) || !is_array($patch->participants)) {
			continue;
		}

		$participants = [];

		$index = 0;
		foreach ($patch->participants as $participant) {
			$userId = go()->getDbConnection()
				->selectSingleValue('id')
				->from("core_user")
				->where("email", '=', $participant->email)
				->single();

			if($userId) {
				$id = $userId;
			} else {
				$participantId = go()->getDbConnection()
					->selectSingleValue('id')
					->from("calendar_participant")
					->where("email", '=', $participant->email)
					->where("eventId", '=', $o['fk'])
					->single();

				$id = $participantId ? $participantId : "index_" . $index++;
			}

			$participants[$id] = $participant;
		}

		$patch->participants = (object) $participants;

		unset($o['patch']);

		go()->getDbConnection()
			->update(
				"calendar_recurrence_override",
		['patch' => json_encode($patch)],
			$o)
			->execute();
	}

};

$updates["202508281104"][] = "alter table calendar_preferences add personalCalendarId INT UNSIGNED NULL AFTER defaultCalendarId;";
$updates["202508281104"][] = "alter table calendar_preferences
    add constraint calendar_preferences_calendar_personal_calendar_id_fk
        foreign key (personalCalendarId) references calendar_calendar (id)
            on delete set null;";

$updates["202508281104"][] = "UPDATE calendar_preferences set personalCalendarId = defaultCalendarId where defaultCalendarId is not null;";

$updates["202509011354"][] = "alter table calendar_calendar_user add column syncToDevice tinyint default 1 not null after `timeZone`";

$updates["202509151158"][] = "CREATE TABLE  IF NOT EXISTS `calendar_view` (
	`id` int UNSIGNED NOT NULL AUTO_INCREMENT,
	`ownerId` int NOT NULL,
	`name` varchar(50) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci DEFAULT NULL,
	`aclId` int NOT NULL,
	`calendarIds` MEDIUMTEXT,
	`groupIds` MEDIUMTEXT,
	`defaultView` varchar(20) NULL DEFAULT NULL,
	PRIMARY KEY (`id`),
	INDEX `calendar_view_aclId_idx` (`aclId` ASC),
	INDEX `ownerId` (`ownerId` ASC),
	CONSTRAINT `calendar_view_aclId`
		FOREIGN KEY (`aclId`)
			REFERENCES `core_acl` (`id`)
			ON DELETE RESTRICT
			ON UPDATE RESTRICT,
	CONSTRAINT `calendar_View_ownerId`
		FOREIGN KEY (`ownerId`)
		REFERENCES `core_user` (`id`)
		ON DELETE RESTRICT
		ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;";

$updates["202509151158"][] = function() {
	$hasOldViewTable = go()->getDbConnection()->query("SHOW TABLES LIKE 'cal_views'")->fetch();
	if(empty($hasOldViewTable))
		return;

	$rows = go()->getDbConnection()->exec("INSERT IGNORE INTO calendar_view (id,ownerId, name, aclId, defaultView) SELECT id, user_id, name, acl_id, if(merge=1, null, 'split-5') from cal_views");

	$calendarsUpdateStmt = go()->getDbConnection()->getPDO()->prepare("UPDATE calendar_view SET calendarIds = ? WHERE id = ?");
	$calendarsStmt = go()->getDbConnection()->query("SELECT view_id, GROUP_CONCAT(calendar_id) as ids from cal_views_calendars GROUP BY view_id");
	foreach($calendarsStmt as $row) {
		$ids = array_map(fn($id) => (string)$id, explode(',', $row['ids']));
		$calendarsUpdateStmt->execute([json_encode($ids), $row['view_id']]);
	}

	$groupsUpdateStmt = go()->getDbConnection()->getPDO()->prepare("UPDATE calendar_view SET groupIds = ? WHERE id = ?");
	$groupsStmt = go()->getDbConnection()->query("SELECT view_id, GROUP_CONCAT(group_id) as ids from cal_views_groups GROUP BY view_id");
	foreach($groupsStmt as $row) {
		$ids = array_map(fn($id) => (string)$id, explode(',', $row['ids']));
		$groupsUpdateStmt->execute([json_encode($ids), $row['view_id']]);
	}
};

$updates["202509161101"][] = "ALTER TABLE `calendar_preferences` CHANGE COLUMN `startView` `startView` VARCHAR(20) NULL DEFAULT 'month';";

$updates['202510071214'][] = "ALTER TABLE `calendar_calendar` ADD COLUMN `publishKey` CHAR(20) NULL AFTER `highestItemModSeq`;";


$updates['202510091209'][] = 'update calendar_recurrence_override set patch = replace(patch, \'"status":"cancelled"\', \'"excluded":true\')
where patch like \'%"status":"cancelled"%\'';

$updates['202511241214'][] = 'alter table calendar_calendar_user
    alter column syncToDevice set default 0;';

$updates['202511280942'][] = function() {
	// move jitsi settings into own module
	go()->getDbConnection()->exec("update core_module set package='community', enabled=1 where name='jitsimeet'");

	$modId = go()->getDbConnection()->selectSingleValue("id")->from("core_module")->where(['name' => 'jitsimeet'])->single();

	if(!$modId) {
		$mod = \go\modules\community\jitsimeet\Module::get()->install();
		$modId = $mod->id;
	}

	if(!$modId) {
		throw new Exception("Failed to install jitsimeet");
	}

	$calendarModId = go()->getDbConnection()->selectSingleValue("id")->from("core_module")->where(['package'=>'community', 'name' => 'calendar'])->single();

	if(!$calendarModId) {
		throw new Exception("Failed to get calendar module ID");
	}

	go()->getDbConnection()->updateIgnore("core_setting", ['moduleId' => $modId], ['moduleId' => $calendarModId])->execute();


};

$updates['202512030900'][] = 'create index calendar_event_status_index
    on calendar_event (status);';

$updates['202602160945'][] = function() {
	\go\modules\community\calendar\cron\ImportWebcalIcs::install("*/15 * * * *");
};

$updates['202602160945'][] = "ALTER TABLE `calendar_resource_group` ADD COLUMN `autoAccept` TINYINT(1) NOT NULL DEFAULT 1 AFTER `description`;";

$updates['202604211050'][] = "ALTER TABLE `calendar_calendar` ADD COLUMN `webcalHash` CHAR(40) COLLATE ascii_bin NULL DEFAULT NULL AFTER `webcalUri`;";

$updates['202605281632'][] = "ALTER TABLE `calendar_preferences` ADD COLUMN multiLine TINYINT(1) DEFAULT 0 NOT NULL AFTER `showDeclined`;";


$updates['202610051128'][] = "update calendar_calendar set ownerId = null where groupId is not null;";

$updates['202610051128'][] = "update calendar_event set replyTo = replace(lower(replyTo), 'mailto:', '')";

$updates['202610061549'][] = "alter table calendar_view
    drop foreign key calendar_View_ownerId;";

$updates['202610061549'][] = "alter table calendar_view
    add constraint calendar_View_ownerId
        foreign key (ownerId) references core_user (id)
            on delete cascade;";

$updates['202610090902'][] = "update calendar_event set createdBy = null where createdBy not in (select id from core_user);";

$updates['202610090902'][] = "update calendar_event set modifiedBy = createdBy where modifiedBy='0';";

//ALTER TABLE calendar_event
//    ADD INDEX calendar_event_range_idx (firstOccurrence, lastOccurrence, status, privacy);

$updates['202610091000'][] = "ALTER TABLE `calendar_calendar_event`
    ADD INDEX `calendar_calendar_event_calendar_event_idx` (`calendarId` ASC, `eventId` ASC),
    DROP INDEX `fk_calendar_calendar_event_calendar_calendar1_idx`,
    DROP INDEX `fk_calendar_calendar_event_calendar_event1_idx`;";

// Resource principals were not updated when the admin of the resource group changed.
$updates['202610121000'][] = "UPDATE core_principal p
	JOIN core_entity et ON et.id = p.entityTypeId AND et.name = 'Calendar'
	JOIN calendar_calendar c ON c.id = p.entityId
	JOIN calendar_resource_group rg ON rg.id = c.groupId
	JOIN core_user u ON u.id = rg.defaultOwnerId
	SET p.email = u.email, p.description = IFNULL(c.description, u.displayName)
	WHERE c.groupId IS NOT NULL;";

// The CalDAV uri is per calendar. An event is stored once for all calendars it's in, and every CalDAV client must keep
// the name it used for its copy.
$updates['202611091200'][] = "ALTER TABLE `calendar_calendar_event`
	ADD `uri` VARCHAR(512) NULL AFTER `calendarId`,
	ADD INDEX `calendar_calendar_event_uri_idx` (`calendarId` ASC, `uri`(191) ASC);";

$updates['202611091200'][] = "UPDATE calendar_calendar_event cce
	JOIN calendar_event e ON e.eventId = cce.eventId
	SET cce.uri = e.uri;";

$updates['202611091200'][] = "ALTER TABLE `calendar_event` DROP COLUMN `uri`;";

$updates['202611091200'][] = "delete from calendar_schedule_object;";

$updates['202611121200'][] = "ALTER TABLE `calendar_preferences` ADD COLUMN showCategoryColor TINYINT(1) DEFAULT 0 NOT NULL AFTER `multiLine`;";

$updates['202611181200'][] = "ALTER TABLE `calendar_preferences` ADD COLUMN printWeekInGrid TINYINT(1) DEFAULT 0 NOT NULL AFTER `showCategoryColor`;";

// Subscribers of a calendar can choose to get the notifications that the creator of an event set #37829
$updates['202611231200'][] = "ALTER TABLE `calendar_calendar_user` ADD COLUMN `useCreatorAlerts` TINYINT(1) NULL DEFAULT NULL AFTER `includeInAvailability`;";

// The cached iCalendar data of a private event may contain the participants, which others may no longer see. The data
// of the owners is kept, because it may be the original data of an invitation.
$updates['202611231300'][] = "UPDATE calendar_event_user eu
	JOIN calendar_event e ON e.eventId = eu.eventId
	SET eu.veventBlobId = NULL
	WHERE e.privacy != 'public'
	AND NOT EXISTS (
		SELECT 1 FROM calendar_calendar_event cce
		JOIN calendar_calendar cal ON cal.id = cce.calendarId
		WHERE cce.eventId = e.eventId AND cal.ownerId = eu.userId
	);";

// The web client saved the "until" of a recurrence as a date. For events with a time that left out the occurrence on
// that day. Store it as the end of that day, like CalendarEvent does on save, and include that day in lastOccurrence.
$updates['202611232200'][] = function() {
	$db = go()->getDbConnection();
	$stmt = $db->select('eventId, recurrenceRule, timeZone, duration, lastOccurrence')
		->from('calendar_event')
		->where('showWithoutTime', '=', 0)
		->andWhere('recurrenceRule', 'LIKE', '%"until":"____-__-__"%');

	foreach($stmt as $row) {
		$rule = json_decode($row['recurrenceRule']);
		if(empty($rule->until) || strlen($rule->until) != 10) {
			continue;
		}
		$rule->until .= 'T23:59:59';

		$tz = $row['timeZone'] ? new DateTimeZone($row['timeZone']) : null;
		// a local date time in the time zone of the event
		$lastOccurrence = (new DateTime($rule->until, $tz))->add(new DateInterval($row['duration']))->format('Y-m-d H:i:s');
		if(isset($row['lastOccurrence']) && $row['lastOccurrence'] > $lastOccurrence) {
			$lastOccurrence = $row['lastOccurrence']; // an override may be later
		}

		$db->update('calendar_event', [
			'recurrenceRule' => json_encode($rule),
			'lastOccurrence' => $lastOccurrence
		], ['eventId' => $row['eventId']])->execute();

		// the cached iCalendar data has the old UNTIL
		$db->update('calendar_event_user', ['veventBlobId' => null], ['eventId' => $row['eventId']])->execute();
	}
};

// The creator of a private event may see its details again, also in a calendar of someone else #38473. Their cached
// iCalendar data was made without them. icsBlob() makes it again with a new modifiedAt, so the ETag changes and a
// CalDAV client can't save its copy without the details over the event.
$updates['202612111500'][] = "UPDATE calendar_event_user eu
	JOIN calendar_event e ON e.eventId = eu.eventId
	SET eu.veventBlobId = NULL
	WHERE e.privacy != 'public'
	AND eu.userId = e.createdBy
	AND NOT EXISTS (
		SELECT 1 FROM calendar_calendar_event cce
		JOIN calendar_calendar cal ON cal.id = cce.calendarId
		WHERE cce.eventId = e.eventId AND cal.ownerId = eu.userId
	);";
