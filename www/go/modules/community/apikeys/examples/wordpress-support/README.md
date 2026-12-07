# GroupOffice Support form for WordPress

An example WordPress plugin that turns a form on your website into a ticket in the GroupOffice Support module. It uses
the JMAP API with an API key. The key stays on the WordPress server.

Use it as a starting point. It is an example, not a maintained plugin.

## What it does

1. The `[groupoffice_support_form]` shortcode shows a form with name, e-mail, subject and message.
2. A submitted form is checked against automated submissions:
   - a WordPress nonce,
   - a hidden honeypot field,
   - a signed timestamp: a form submitted faster than the minimum time is refused,
   - a rate limit per IP address and in total per hour,
   - optionally a [Cloudflare Turnstile](https://www.cloudflare.com/products/turnstile/) CAPTCHA.
3. The customer is found by e-mail address: first a user, then a contact. If there is none, the plugin creates a
   contact in the configured address book.
4. The plugin creates a ticket in the configured support list with the message as description.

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
5. Give this user access to the Support and Address book modules.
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

## Why the message isn't a comment

The support client posts the first message as a comment. When an API user posts a comment on someone else's ticket,
GroupOffice treats it as an agent reply and e-mails it to the customer. A public form that does this can be abused to
send e-mail to any address. The plugin therefore puts the message in the description of the ticket.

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

```json
[["SupportTicket/set", {"create": {"t": {
	"tasklistId": "3", "customerId": "Contact:57", "title": "Subject",
	"description": "Message", "start": "2026-12-07", "due": "2026-12-08"
}}}, "t"]]
```

More about the API: https://www.group-office.com/docs/latest/developer/jmap.html
