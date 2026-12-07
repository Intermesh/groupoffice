# GroupOffice Support form for WordPress

An example WordPress plugin that turns a form on your website into a ticket in the GroupOffice Support module. It uses
the JMAP API with an API key. The key stays on the WordPress server.

Use it as a starting point. It is an example, not a maintained plugin.

## What it does

1. The `[groupoffice_support_form]` shortcode shows a form with name, e-mail, subject, message and attachments.
2. A submitted form is checked against automated submissions:
   - a WordPress nonce,
   - a hidden honeypot field,
   - a signed timestamp: a form submitted faster than the minimum time is refused,
   - a rate limit per IP address and in total per hour,
   - optionally a [Cloudflare Turnstile](https://www.cloudflare.com/products/turnstile/) CAPTCHA,
   - the number, size and type of the attachments. WordPress detects the type from the file, not from the browser.
3. The customer is found by e-mail address: first a user, then a contact. If there is none, the plugin creates a
   contact in the configured address book.
4. The plugin uploads the attachments and creates a ticket in the configured support list. The message is the first
   comment of the ticket, from the customer, with the attachments. It looks like a ticket that was sent by e-mail.

### GroupOffice version

The message as comment and the attachments need GroupOffice 26.0.67 or newer. The plugin checks the version (once per
12 hours). With an older version the message is the description of the ticket, and the form has no attachments. The
settings page shows a warning then.

Use the `gosupport_supports_comment` filter only for a development version that has the feature but reports an older
version number. On an older version a comment of the API user is mailed to the address in the form.

GroupOffice doesn't send an e-mail to the address that was entered in the form. Only the agents get a notification,
when "Notify agents" is enabled for the support list. The customer gets an e-mail only when an agent replies.
Spam that gets through the form's checks stays in the support list and isn't mailed to third parties.

The e-mail address isn't verified. Like a forged sender with the IMAP import, a visitor can create a ticket in the name
of an existing customer or user. Check the ticket before you reply with information that only the customer should see.

### Keep the API key secret

The key can do more than the form. With it, someone could create a contact with any address, create a ticket for it and
add a comment, and GroupOffice mails that comment to the address. Keep the key on the WordPress server only. When
WordPress is compromised, delete the key in System settings → API keys right away and create a new one.

## Setting up GroupOffice

1. Install the **API keys** module.
2. Create a **support list** just for the website, e.g. "Website".
3. Create an **address book** for new customers from the website, e.g. "Website customers".
4. Create a **user** for the API, e.g. "wordpress". It needs no password login.
5. Give this user access to the Support, Address book and Comments modules.
6. Give the user:
   - **Create** permission on the website support list,
   - **Create** permission on the website address book.

   Don't give it more. With "Create" the key can add tickets and read the tickets of the website list, but nothing in
   your other support lists. Move tickets to another list after triage to keep them out of reach of the key.
7. As administrator, create an **API key** for this user in System settings → API keys. Copy the key: it is shown once.
8. Note the IDs of the support list and the address book. You can find them in the URL or with the API.

## Setting up WordPress

1. Copy the `wordpress-support` folder to `wp-content/plugins/` and activate "GroupOffice Support Form".
2. Go to Settings → GroupOffice Support and fill in the GroupOffice URL, the API key and the IDs.
3. Optional: create a Turnstile widget at Cloudflare and fill in the site key and the secret key.
4. Put `[groupoffice_support_form]` on a page.
5. Exclude that page from your page cache. A cached form has an expired nonce and timestamp, and then every submit
   fails with "Your request could not be verified".

### Behind a proxy or CDN

The rate limit uses `REMOTE_ADDR`. Behind a reverse proxy or CDN this is the address of the proxy, so all visitors share
one limit. Set the real address with the `gosupport_client_ip` filter, from a header that your proxy sets, for example
for Cloudflare:

```php
add_filter('gosupport_client_ip', function (string $ip): string {
	return $_SERVER['HTTP_CF_CONNECTING_IP'] ?? $ip;
});
```

Don't use `X-Forwarded-For` unless your proxy overwrites it: visitors can set it themselves.

## The message as comment

GroupOffice mails a comment on a ticket to the customer, unless the customer wrote it. When an API user posts a comment
for a customer, GroupOffice would mail it to the address in the form, so the form could be used to send e-mail to any
address.

The plugin posts the message with `"mailStatus": "received"`, like a message that GroupOffice imported from e-mail.
GroupOffice then shows the customer as the author and doesn't mail it. It only allows this for the first comment of a
ticket that the API user created itself. Any other comment of the API user is mailed to the customer.

GroupOffice refuses a comment that looks like a script, also when it's escaped, for example when a customer pastes code
with `<script>`. The plugin replaces `<` and `>` with the look-alikes `‹` and `›`, and puts an invisible space in
`javascript:`, `style=` and encoded characters like `%3C`. The message reads the same.

If the comment is refused anyway, the ticket exists without its message. The PHP error log of WordPress has the ticket
number.

## API calls

The plugin makes these JMAP calls to `<url>/api/jmap.php` with the header `Authorization: Bearer <key>`:

```json
[["Principal/query", {"filter": {"email": "jane@example.com", "preferUser": true}, "limit": 1}, "q"]]
```

When nothing is found:

```json
[["Contact/set", {"create": {"c": {
	"addressBookId": 12, "isOrganization": false, "firstName": "Jane", "lastName": "Doe",
	"emailAddresses": [{"type": "work", "email": "jane@example.com"}]
}}}, "c"]]
```

The customer ID is the principal ID: a user ID like `"4"`, or `"Contact:<id>"` for a contact.

Every attachment is uploaded to `<url>/api/upload.php` as the request body, with the headers `Content-Type` and
`X-File-Name: UTF-8''<URL-encoded name>`. The response has the blob ID in `id`.

The ticket and its first comment are created in one request. The comment refers to the new ticket with a result
reference:

```json
[
	["SupportTicket/set", {"create": {"t": {
		"tasklistId": "3", "customerId": "Contact:57", "title": "Subject",
		"start": "2026-12-07", "due": "2026-12-08"
	}}}, "t"],
	["Comment/set", {"create": {"c": {
		"entity": "SupportTicket",
		"#entityId": {"resultOf": "t", "name": "SupportTicket/set", "path": "/created/t/id"},
		"text": "Message as HTML",
		"mailStatus": "received",
		"attachments": [{"blobId": "4fdc...", "name": "invoice.pdf"}]
	}}}, "c"]
]
```

Before 26.0.67 the plugin sends `"description": "Message"` with the ticket instead of the comment.

More about the API: https://www.group-office.com/docs/latest/developer/jmap.html
