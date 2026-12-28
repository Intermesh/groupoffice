<?php

namespace go\modules\community\mcp;

/**
 * How-to texts for the model, per entity, returned by describe_entity
 *
 * The model doesn't see the code, so these explain what the schema can't: which IDs to look up first and in which
 * order, and side effects like invitations.
 */
class Recipes
{
	/**
	 * How to show an uploaded image inside a text. {@see \go\core\fs\Blob::parse()} finds the blob ID in the URL when the
	 * item is saved, and the clients load the image by that ID. A blob ID without the URL isn't recognized.
	 */
	const INLINE_IMAGES = "To show an image inside the text, upload it with create_blob or create_upload_url and use its blobId in this URL: "
		. "<img src=\"/api/download.php?blob=<blobId>\"> in HTML, or ![name](/api/download.php?blob=<blobId>) in Markdown. "
		. "Use the URL exactly like this, not only the blobId. The image is stored with the item automatically when you save it: "
		. "don't add it to \"attachments\" too.";

	const RECIPES = [
		'Registration' => "Register time with Registration/set create:\n"
			. "- employeeId: your own user ID from whoami, unless you register time for someone else.\n"
			. "- projectId: find the project with Project3/query and a text filter. Ask the user when more than one matches.\n"
			. "- activityId: an Activity, like work, leave or sickness (Activity/query). Ask the user when it isn't clear.\n"
			. "- startDate \"YYYY-MM-DD\", startTime \"HH:MM:SS\" and bookedMinutes, like 120 for 13:00 to 15:00, in the user's timezone from whoami.\n"
			. "- comment: what the time was spent on.\n"
			. "A registration that overlaps another one of the same employee on that day is refused. Project3 and Activity must be allowed for this key to look them up, and the user must be an employee; otherwise ask the user to register the time in GroupOffice.",

		'CalendarEvent' => "List appointments with CalendarEvent/query and expandRecurrences: true, a filter with \"after\" and \"before\", and timeZone. Then CalendarEvent/get with the IDs; a recurring event has an ID per occurrence.\n"
			. "Create an appointment with CalendarEvent/set create:\n"
			. "- calendarId: the user's calendar, from Calendar/query.\n"
			. "- title, start \"YYYY-MM-DDTHH:MM:SS\" in timeZone (the user's timezone from whoami), duration like \"PT1H\".\n"
			. "- participants: a map of keys to {\"email\", \"name\", \"roles\": {\"attendee\": true}}, with the user as {\"roles\": {\"owner\": true, \"attendee\": true}}. Find people with Principal/query.\n"
			. "- onlineMeeting: \"jitsi\" adds a video meeting link to the location and description, also on update. Only when the user asks for a video meeting.\n"
			. "Invitations can't be sent by an AI assistant: don't use sendSchedulingMessages. Participants with a GroupOffice account see the event in their calendar. Ask the user to send the invitations to others in GroupOffice.",

		'Comment' => "Add a comment with Comment/set create: entity (like \"SupportTicket\"), entityId and text (HTML).\n"
			. "A comment on a support ticket would be e-mailed to the customer, but AI assistants can't send e-mail. Write a "
			. "reply as a draft with section \"draft\": the user checks it in GroupOffice and sends it. Use section \"private\" "
			. "for an internal note that is never sent.\n"
			. self::INLINE_IMAGES . " The text of a comment is always HTML.",

		'Note' => "Create a note with Note/set create:\n"
			. "- noteBookId: from NoteBook/query.\n"
			. "- name and content. Content is HTML; for Markdown set type \"markdown\".\n"
			. "- " . self::INLINE_IMAGES . "\n"
			. "To store a file at an item, like a document at a project: create_blob, then <Entity>/set update with \"attachments\": [{\"blobId\": \"...\"}]. To link a note to an item, use Link/set create with fromEntity, fromId, toEntity and toId, when Link may be used.",

		'FinanceDocument' => "Book a purchase invoice of a supplier with FinanceDocument/set create:\n"
			. "- bookId: the book with type \"purchaseinvoice\" (FinanceBook/query, then get the type). Other types are quote, salesorder, salesinvoice and purchaseorder.\n"
			. "- customerId: the supplier, an organization Contact. Find it with Contact/query, like on its name or VAT number. A new supplier can be created in the same jmap_write call and referred to as \"#<client ID>\".\n"
			. "- number: the invoice number of the supplier.\n"
			. "- date and expiresAt (due date) as \"YYYY-MM-DD\", and reference with a short description.\n"
			. "- itemGroups: [{\"items\": [{\"description\", \"quantity\", \"unitPrice\" (excluding VAT), \"priceEntryMode\": \"excl\", \"vatRateId\"}]}]. The VAT rates are in Business/get (vatRates of the business of the book). Afterwards compare totalPrice of FinanceDocument/get (jmap_read, properties [\"totalPrice\", \"status\"]) with the total of the invoice.\n"
			. "- attachments: [{\"blobId\", \"name\"}] with the PDF: create_upload_url for a local file, create_blob or an e-mail attachment.\n"
			. "- recurringPayment: true when the supplier collects it by direct debit.\n"
			. "Without expiresAt the payment term of the debtor profile is used. A paid invoice gets a Payment, see that entity.",

		'Payment' => "Register a payment of an invoice with Payment/set create: documentId (the FinanceDocument, may be \"#<client ID>\"), "
			. "date \"YYYY-MM-DD\", amount including VAT and checked: true. The business and customer are taken from the document. The amount is "
			. "positive, also for a purchase invoice. When the checked payments of a document add up to its total, the "
			. "document gets completedAt and the status \"complete\". Put a transaction ID in reference and the account in "
			. "contraAccountName and contraAccountNumber.",

		'Link' => "Link two items with Link/set create: fromEntity, fromId, toEntity and toId, and optionally description.\n"
			. "An e-mail message in a mailbox isn't an item yet: link it with email_link, which stores a copy as a "
			. "\"LinkedEmail\". Read a linked e-mail with email_linked_get and the toId of the link."
	];

	/**
	 * The recipe of an entity
	 */
	public static function forEntity(string $entityName): ?string
	{
		return self::RECIPES[$entityName] ?? null;
	}
}
