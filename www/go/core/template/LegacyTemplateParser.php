<?php

namespace go\core\template;

use DateTimeInterface;
use go\core\model\User;
use go\modules\community\addressbook\model\Address;
use go\modules\community\addressbook\model\Contact;
use go\modules\community\addressbook\model\Date;
use go\modules\community\addressbook\model\EmailAddress;
use go\modules\community\addressbook\model\PhoneNumber;
use go\modules\community\addressbook\model\Url;

/**
 * The tags of the old template syntax, as old e-mail and document templates use them
 *
 * - {contact:first_name}, {company:name}: the fields of a model, by the prefix it was added with. A contact also has
 *   the computed fields of the old templates, like "salutation", "sirmadam", "formatted_address", "cellular" and
 *   "email2", its custom fields by database name and the fields of its organization as {company:...}.
 * - {user:name}, {usercompany:name}: the current user, its contact and its organization.
 * - {salutation}, {date} and values added with {@see addValue()}.
 * - %contact:first_name%: the same, but only for fields that exist.
 * - <gotpl if="contact:first_name">...</gotpl>: the content only when the field has a value. In HTML it's stored as
 *   &lt;gotpl ...&gt;, see {@see $openTagSymbol}, but an element <gotpl> works too.
 *
 * Tags are case-insensitive. A tag with a prefix that has a model, or that's always known (user, usercompany and
 * company with a contact), is removed when the field is empty or doesn't exist. Other text in braces, like CSS, is left
 * alone. Values are encoded for HTML, unless the constructor is given another encoder.
 *
 * For a document:
 *
 * ```
 * $parser = new LegacyTemplateParser();
 * $parser->addModel('contact', $contact);
 * $html = $parser->parse($html);
 * ```
 *
 * Together with the {{contact.firstName}} syntax, see {@see \go\core\TemplateParser::enableLegacyTags()}.
 */
class LegacyTemplateParser
{
	/**
	 * How "<" of a <gotpl> condition is written in the template. In HTML that the user typed it's encoded.
	 */
	public string $openTagSymbol = '&lt;';

	/**
	 * How ">" of a <gotpl> condition is written in the template
	 */
	public string $closeTagSymbol = '&gt;';

	/**
	 * @var array<string, object|array|null>
	 */
	private array $models = [];

	/**
	 * @var array<string, string>
	 */
	private array $values = [];

	/**
	 * @var array<string, array<string, mixed>> The attributes of a prefix, once they're needed
	 */
	private array $attributes = [];

	private bool $userTags = true;

	/**
	 * See {@see setCheckPermissions()}
	 */
	private bool $checkPermissions = false;

	/**
	 * @var callable(string): string
	 */
	private $encoder;

	/**
	 * @param callable(string): string|null $encoder Encodes a value for the content, like for XML in a document.
	 *   Without it values are encoded for HTML.
	 */
	public function __construct(?callable $encoder = null)
	{
		$this->encoder = $encoder ?? fn(string $value): string => htmlspecialchars($value, ENT_COMPAT, 'UTF-8');
	}

	/**
	 * Fill the tags with this prefix, like {contact:first_name} for the prefix "contact", with the fields of a model
	 *
	 * @param string $prefix Without the colon
	 * @param object|array|null $model An entity, a model of the old framework or an array. Null removes the tags
	 *   of the prefix.
	 * @return $this
	 */
	public function addModel(string $prefix, object|array|null $model): static
	{
		$this->models[strtolower($prefix)] = $model;
		unset($this->attributes[strtolower($prefix)]);
		return $this;
	}

	/**
	 * Fill a tag, like {body}
	 *
	 * @param string $tag Without the braces, like "body" or "contact:salutation"
	 * @param string|null $value
	 * @return $this
	 */
	public function addValue(string $tag, ?string $value): static
	{
		$this->values[$tag] = (string) $value;
		return $this;
	}

	/**
	 * Whether {user:...} and {usercompany:...} are filled with the current user. They are by default, as in the old
	 * templates.
	 *
	 * @param bool $enabled
	 * @return $this
	 */
	public function setUserTags(bool $enabled): static
	{
		$this->userTags = $enabled;
		unset($this->attributes['user'], $this->attributes['usercompany']);
		return $this;
	}

	/**
	 * Leave out the organization of a contact, as {company:...}, when the current user may not read it. Models that are
	 * added aren't checked.
	 *
	 * @param bool $check
	 * @return $this
	 */
	public function setCheckPermissions(bool $check): static
	{
		$this->checkPermissions = $check;
		$this->attributes = [];
		return $this;
	}

	/**
	 * Whether a text has tags of the old syntax
	 *
	 * @param string $content
	 * @return bool
	 */
	public static function hasTags(string $content): bool
	{
		return (bool) preg_match('/\{[a-z][a-z0-9_]*(:[^{}\s]+)?}|%[a-z][a-z0-9_]*:[^%\s]+%|gotpl/i', $content);
	}

	/**
	 * Fill the tags of the old syntax
	 *
	 * @param string $content
	 * @return string
	 */
	public function parse(string $content): string
	{
		[$content, $values] = $this->prepare($content);
		return strtr($content, $values);
	}

	/**
	 * Evaluate the conditions and put a placeholder for every tag, so that another parser, like
	 * {@see \go\core\TemplateParser}, can't read the values as its own syntax. Put the values back with strtr().
	 *
	 * @param string $content
	 * @param array<string, mixed> $models Models for the prefixes that weren't added with {@see addModel()}, like
	 *   those of the other parser. Only entities, models of the old framework and arrays are used.
	 * @return array{0: string, 1: array<string, string>} The content and the encoded values by placeholder
	 */
	public function prepare(string $content, array $models = []): array
	{
		if ($this->openTagSymbol === '&lt;') {
			// a condition that's an element of the HTML, like in a template that wasn't typed in the editor
			$content = preg_replace('/<(\/?)gotpl(\s[^>]*)?>/i', '&lt;$1gotpl$2&gt;', $content);
		}
		$content = $this->fixTags($content);
		$attributes = $this->attributesFor($content, $models);

		$content = $this->parseConditions($content, $attributes);

		// The first of tags that differ only in case wins, as with the old str_ireplace()
		$byKey = [];
		foreach ($attributes as $tag => $value) {
			$key = strtolower($tag);
			if (!array_key_exists($key, $byKey)) {
				$byKey[$key] = $value;
			}
		}

		$knownPrefixes = $this->knownPrefixes($models);
		$values = [];
		$placeholder = function(string $value) use (&$values): string {
			$key = "\u{E000}" . count($values) . "\u{E001}";
			$values[$key] = $value === '' ? '' : ($this->encoder)($value);
			return $key;
		};

		$content = preg_replace_callback('/\{([^{}\s]+)}/', function($matches) use ($byKey, $knownPrefixes, $placeholder) {
			$key = strtolower($matches[1]);
			if (array_key_exists($key, $byKey)) {
				return $placeholder((string) $byKey[$key]);
			}
			$colon = strpos($key, ':');
			if ($colon !== false && in_array(substr($key, 0, $colon), $knownPrefixes, true)) {
				return '';
			}
			return $matches[0];
		}, $content);

		$content = preg_replace_callback('/%([^%\s]+)%/', function($matches) use ($byKey, $placeholder) {
			$key = strtolower($matches[1]);
			return array_key_exists($key, $byKey) ? $placeholder((string) $byKey[$key]) : $matches[0];
		}, $content);

		return [$content, $values];
	}

	/**
	 * The prefixes whose tags are removed when they have no value
	 *
	 * @param array<string, mixed> $models
	 * @return string[]
	 */
	private function knownPrefixes(array $models): array
	{
		$prefixes = array_keys($this->models);
		foreach ($models as $prefix => $model) {
			if ($this->isModel($model)) {
				$prefixes[] = strtolower($prefix);
			}
		}
		if ($this->userTags) {
			$prefixes[] = 'user';
			$prefixes[] = 'usercompany';
		}
		if (in_array('contact', $prefixes, true)) {
			$prefixes[] = 'company';
		}
		return array_values(array_unique(array_map('strval', $prefixes)));
	}

	private function isModel(mixed $model): bool
	{
		return is_array($model) || $model instanceof \go\core\orm\Entity || $model instanceof \GO\Base\Db\ActiveRecord;
	}

	/**
	 * The values of the tags that the content uses
	 *
	 * @param string $content
	 * @param array<string, mixed> $models
	 * @return array<string, mixed>
	 */
	private function attributesFor(string $content, array $models): array
	{
		$attributes = [
			'salutation' => go()->t("Dear sir/madam"),
			'date' => (new \DateTime())->format(self::dateFormat())
		];
		if (!isset($this->models['contact'])) {
			$attributes['contact:salutation'] = go()->t("Dear sir/madam");
		}

		preg_match_all('/(?:\{|%|if=")\s*([a-z][a-z0-9_]*):/i', $content, $matches);
		foreach (array_unique(array_map('strtolower', $matches[1])) as $prefix) {
			$attributes = array_merge($attributes, $this->prefixAttributes($prefix, $content, $models));
		}

		return array_merge($attributes, $this->values);
	}

	/**
	 * @param string $prefix
	 * @param string $content
	 * @param array<string, mixed> $models
	 * @return array<string, mixed>
	 */
	private function prefixAttributes(string $prefix, string $content, array $models): array
	{
		if (isset($this->attributes[$prefix])) {
			return $this->attributes[$prefix];
		}

		if ($prefix === 'user' || $prefix === 'usercompany') {
			$attributes = $this->userTags ? self::userAttributes() : [];
		} else {
			$model = $this->models[$prefix] ?? null;
			if (!array_key_exists($prefix, $this->models)) {
				foreach ($models as $name => $m) {
					if (strtolower($name) === $prefix && $this->isModel($m)) {
						$model = $m;
					}
				}
			}
			if ($model !== null) {
				$attributes = self::modelAttributes($model, $prefix . ':');
				if ($model instanceof \GO\Base\Db\ActiveRecord) {
					$attributes = array_merge($attributes, self::relationAttributes($content, $model, $prefix . ':'));
				}
				if ($prefix !== 'company' && !$this->mayUseOrganization($model, $models)) {
					$attributes = array_filter($attributes, fn($tag) => !str_starts_with($tag, 'company:'), ARRAY_FILTER_USE_KEY);
				}
			} else if ($prefix === 'company') {
				// the organization of the contact, which comes with the fields of the contact
				$attributes = array_filter(
					$this->prefixAttributes('contact', $content, $models),
					fn($tag) => str_starts_with($tag, 'company:'),
					ARRAY_FILTER_USE_KEY
				);
			} else {
				$attributes = [];
			}
		}

		return $this->attributes[$prefix] = $attributes;
	}

	/**
	 * Whether the {company:...} tags are the organization of this contact: not when the template has a company of its
	 * own, or when the user may not read the organization
	 *
	 * @param object|array $model
	 * @param array<string, mixed> $models
	 */
	private function mayUseOrganization(object|array $model, array $models): bool
	{
		if (!$model instanceof Contact || $model->isOrganization) {
			return true;
		}
		if (isset($this->models['company']) || $this->isModel(array_change_key_case($models)['company'] ?? null)) {
			return false;
		}
		if (!$this->checkPermissions) {
			return true;
		}
		$ids = $model->getOrganizationIds();
		return !isset($ids[0]) || (bool) Contact::findById($ids[0])?->hasPermissionLevel(\go\core\model\Acl::LEVEL_READ);
	}

	/**
	 * The fields of a model for the tags of a prefix
	 *
	 * Empty fields are left out, except the computed fields of a contact. Dates are formatted in the date format of
	 * the user, with the time when it isn't midnight.
	 *
	 * @param object|array $model
	 * @param string $tagPrefix Like "contact:"
	 * @return array<string, scalar>
	 */
	public static function modelAttributes(object|array $model, string $tagPrefix): array
	{
		if (is_array($model)) {
			$attributes = $model;
		} else if ($model instanceof \GO\Base\Db\ActiveRecord) {
			$attributes = $model->getAttributes('formatted');
		} else if (method_exists($model, 'toArray')) {
			$attributes = $model->toArray();
		} else {
			$attributes = get_object_vars($model);
		}

		if (is_object($model) && method_exists($model, "getCustomFields")) {
			$attributes = array_merge($attributes, $model->getCustomFields(true)->toArray());
		}

		$attributes = self::prefixNonEmpty($attributes, $tagPrefix);

		if ($model instanceof Contact) {
			$attributes = array_merge($attributes, $model->isOrganization
				? self::companyAttributes($model, $tagPrefix)
				: self::contactAttributes($model, $tagPrefix));
		}

		$attributes = array_map(function($v) {
			if ($v instanceof DateTimeInterface) {
				$format = self::dateFormat();
				if ($v->format('Gi') > 0) {
					$format .= ' ' . self::timeFormat();
				}
				return $v->format($format);
			}
			return $v;
		}, $attributes);

		return array_filter($attributes, "is_scalar");
	}

	/**
	 * The computed fields of a contact that's a person, and the fields of its organization
	 *
	 * @param Contact $contact
	 * @param string $tagPrefix Like "contact:"
	 * @param string $companyTagPrefix For the organization, like "company:"
	 * @return array<string, mixed>
	 */
	public static function contactAttributes(Contact $contact, string $tagPrefix = 'contact:', string $companyTagPrefix = 'company:'): array
	{
		$attributes[$tagPrefix . 'salutation'] = $contact->getSalutation();
		$attributes[$tagPrefix . 'sirmadam'] = $contact->gender == "M" ? go()->t('Sir') : go()->t('Madam');
		$attributes[$tagPrefix . 'title'] = $contact->prefixes;
		$attributes[$tagPrefix . 'suffixes'] = $contact->suffixes;
		$attributes[$tagPrefix . 'first_name'] = $contact->firstName;
		$attributes[$tagPrefix . 'middle_name'] = $contact->middleName;
		$attributes[$tagPrefix . 'last_name'] = $contact->lastName;
		$attributes[$tagPrefix . 'comment'] = $contact->notes;
		$attributes[$tagPrefix . 'sex'] = $contact->gender == "M"
			? go()->t('male', 'community', 'addressbook')
			: go()->t('female', 'community', 'addressbook');

		if (isset($contact->addresses[0])) {
			$a = $contact->addresses[0];
			$attributes[$tagPrefix . 'address'] = $a->address;
			$attributes[$tagPrefix . 'zip'] = $a->zipCode;
			$attributes[$tagPrefix . 'country'] = $a->country;
			$attributes[$tagPrefix . 'city'] = $a->city;
			$attributes[$tagPrefix . 'state'] = $a->state;
			$attributes[$tagPrefix . 'formatted_address'] = $a->getFormatted();
		}

		$birthday = $contact->findDateByType(Date::TYPE_BIRTHDAY, false);
		$attributes[$tagPrefix . 'birthday'] = $birthday && isset($birthday->date) ? $birthday->date->format(self::dateFormat()) : "";

		$attributes[$tagPrefix . 'email'] = $contact->emailAddresses[0]->email ?? "";
		$attributes[$tagPrefix . 'email2'] = $contact->emailAddresses[1]->email ?? "";
		$attributes[$tagPrefix . 'email3'] = $contact->emailAddresses[2]->email ?? "";

		$attributes[$tagPrefix . 'function'] = $contact->jobTitle;
		$attributes[$tagPrefix . 'department'] = $contact->department;

		$phoneTags = [
			PhoneNumber::TYPE_HOME => 'home_phone',
			PhoneNumber::TYPE_WORK => 'work_phone',
			PhoneNumber::TYPE_FAX => 'fax',
			PhoneNumber::TYPE_WORK_FAX => 'work_fax',
			PhoneNumber::TYPE_WORK_MOBILE => 'cellular2',
			PhoneNumber::TYPE_MOBILE => 'cellular',
		];
		foreach ($contact->phoneNumbers as $p) {
			if (isset($phoneTags[$p->type])) {
				$attributes[$tagPrefix . $phoneTags[$p->type]] = $p->number;
			}
		}

		$homepage = $contact->findUrlByType(Url::TYPE_HOMEPAGE, false);
		$attributes[$tagPrefix . 'homepage'] = $homepage instanceof Url ? $homepage->url : "";

		$orgs = $contact->getOrganizationIds();
		if (count($orgs) && ($company = Contact::findById($orgs[0]))) {
			$attributes = array_merge($attributes, self::modelAttributes($company, $companyTagPrefix));
		}

		return $attributes;
	}

	/**
	 * The computed fields of a contact that's an organization
	 *
	 * @param Contact $company
	 * @param string $tagPrefix Like "company:"
	 * @return array<string, mixed>
	 */
	public static function companyAttributes(Contact $company, string $tagPrefix = 'company:'): array
	{
		$attributes[$tagPrefix . 'name'] = $company->name;
		$attributes[$tagPrefix . 'salutation'] = $company->getSalutation();
		$attributes[$tagPrefix . 'comment'] = $company->notes;
		$attributes[$tagPrefix . 'crn'] = $company->registrationNumber;
		$attributes[$tagPrefix . 'vat_no'] = $company->vatNo;
		$attributes[$tagPrefix . 'iban'] = $company->IBAN;
		$homepage = $company->findUrlByType(Url::TYPE_HOMEPAGE, false);
		$attributes[$tagPrefix . 'homepage'] = $homepage instanceof Url ? $homepage->url : "";

		$a = $company->findAddressByType(Address::TYPE_VISIT, true);
		if ($a) {
			$attributes[$tagPrefix . 'address'] = $a->address;
			$attributes[$tagPrefix . 'address_no'] = "";
			$attributes[$tagPrefix . 'zip'] = $a->zipCode;
			$attributes[$tagPrefix . 'country'] = $a->country;
			$attributes[$tagPrefix . 'state'] = $a->state;
			$attributes[$tagPrefix . 'city'] = $a->city;
			$attributes[$tagPrefix . 'formatted_address'] = $a->getFormatted();
		}

		$a = $company->findAddressByType(Address::TYPE_POSTAL, true);
		if ($a) {
			$attributes[$tagPrefix . 'post_address'] = $a->address;
			$attributes[$tagPrefix . 'post_address_no'] = "";
			$attributes[$tagPrefix . 'post_zip'] = $a->zipCode;
			$attributes[$tagPrefix . 'post_country'] = $a->country;
			$attributes[$tagPrefix . 'post_state'] = $a->state;
			$attributes[$tagPrefix . 'post_city'] = $a->city;
			$attributes[$tagPrefix . 'formatted_post_address'] = $a->getFormatted();
		}

		$attributes[$tagPrefix . 'email'] = $company->emailAddresses[0]->email ?? "";
		// The old templates gave the object here, which was left out, so the tag was always empty
		$invoiceEmail = $company->findEmailByType(EmailAddress::TYPE_BILLING, true);
		$attributes[$tagPrefix . 'invoice_email'] = $invoiceEmail ? $invoiceEmail->email : "";

		foreach ($company->phoneNumbers as $p) {
			$attributes[$tagPrefix . ($p->type == PhoneNumber::TYPE_FAX ? 'fax' : 'phone')] = $p->number;
		}

		return $attributes;
	}

	/**
	 * The fields of the current user for {user:...}, with its contact, and of its organization for
	 * {usercompany:...}
	 *
	 * @return array<string, mixed> Empty without a user
	 */
	public static function userAttributes(): array
	{
		$userId = go()->getUserId();
		$user = $userId ? User::findById($userId) : null;
		if (!$user) {
			return [];
		}

		// "name" is what the old user model called the display name
		$userValues = array_merge($user->toArray(), ['name' => $user->displayName]);

		$attributes = [];
		$contact = Contact::findForUser($user->id);
		if ($contact) {
			$attributes = self::prefixNonEmpty($contact->getCustomFields(true)->toArray(), 'user:');
			$attributes = array_merge($attributes, self::contactAttributes($contact, 'user:', 'usercompany:'));
			$attributes['user:sirmadam'] = $contact->gender == "M" ? go()->t('Sir') : go()->t('Madam');

			$orgIds = $contact->getOrganizationIds();
			if (isset($orgIds[0]) && ($company = Contact::findById($orgIds[0]))) {
				$attributes = array_merge($attributes, self::modelAttributes($company, 'usercompany:'));
			}
		}

		return array_merge($attributes, self::modelAttributes($userValues, 'user:'));
	}

	/**
	 * The fields of related models of the old framework, like {project:responsibleUser:name}
	 *
	 * @param string $content
	 * @param \GO\Base\Db\ActiveRecord $model
	 * @param string $tagPrefix
	 * @return array<string, scalar>
	 */
	private static function relationAttributes(string $content, \GO\Base\Db\ActiveRecord $model, string $tagPrefix): array
	{
		$attributes = [];
		$relations = $model->getRelations();
		if (preg_match_all('/' . preg_quote($tagPrefix, '/') . '([^:]+):[^}]+}/i', $content, $matches)) {
			foreach (array_unique($matches[1]) as $relation) {
				if (isset($relations[$relation]) && ($related = $model->$relation) instanceof \GO\Base\Db\ActiveRecord) {
					$prefix = $tagPrefix . $relation . ':';
					$attributes = array_merge($attributes, self::modelAttributes($related, $prefix), self::relationAttributes($content, $related, $prefix));
				}
			}
		}
		return $attributes;
	}

	private static function prefixNonEmpty(array $attributes, string $tagPrefix): array
	{
		$prefixed = [];
		foreach ($attributes as $key => $value) {
			if (!empty($value)) {
				$prefixed[$tagPrefix . $key] = $value;
			}
		}
		return $prefixed;
	}

	private static function dateFormat(): string
	{
		return self::formatUser()->dateFormat ?? 'd-m-Y';
	}

	private static function timeFormat(): string
	{
		return self::formatUser()->timeFormat ?? 'H:i';
	}

	/**
	 * The user whose date format is used: the current user, or the admin when there's none, as in the old templates
	 */
	private static function formatUser(): ?User
	{
		return go()->getAuthState()?->getUser(['dateFormat', 'timeFormat']) ?? User::findById(1, ['dateFormat', 'timeFormat']);
	}

	/**
	 * Move markup inside a tag, like a style that Word or an editor put in it, in front of the tag
	 */
	private function fixTags(string $content): string
	{
		$content = $this->fixConditionTags($content);
		return preg_replace_callback('/{[^}]*}/U', function($matches) {
			if (!str_contains($matches[0], '<')) {
				return $matches[0];
			}
			$tag = stripslashes($matches[0]);
			preg_match_all('/<[^>]*>/', $tag, $xmlTags);
			$replacement = implode('', $xmlTags[0]) . strip_tags($tag);
			//Fix for word not showing the spaces
			return str_replace('<w:t>', '<w:t xml:space="preserve">', $replacement);
		}, $content);
	}

	/**
	 * Word splits text into runs, also inside a tag like <gotpl if="contact:name"> or </gotpl>. The XML tags are
	 * placed in front of the template tag, like fixTags() does.
	 */
	private function fixConditionTags(string $content): string
	{
		$xml = '(?:<[^>]*>)*';
		$open = preg_quote($this->openTagSymbol, '/');
		$close = preg_quote($this->closeTagSymbol, '/');
		$name = implode($xml, array_map(fn($char) => preg_quote($char, '/'), str_split('gotpl')));
		$patterns = [
			'/' . $open . $xml . $name . '(?=[\s<]).*?' . $close . '/s',
			'/' . $open . $xml . '\/' . $xml . $name . $xml . $close . '/',
		];
		foreach ($patterns as $pattern) {
			$result = preg_replace_callback($pattern, function($matches) {
				if (!str_contains($matches[0], '<')) {
					return $matches[0];
				}
				preg_match_all('/<[^>]*>/', $matches[0], $xmlTags);
				$replacement = implode('', $xmlTags[0]) . strip_tags($matches[0]);
				return str_replace('<w:t>', '<w:t xml:space="preserve">', $replacement);
			}, $content);
			if ($result !== null) {
				$content = $result;
			}
		}
		return $content;
	}

	/**
	 * Keep the content of <gotpl if="tag">...</gotpl> when the tag has a value, and remove it otherwise. A <br> in
	 * front of the condition is removed too.
	 *
	 * @param string $content
	 * @param array<string, mixed> $attributes
	 * @return string
	 */
	private function parseConditions(string $content, array $attributes): string
	{
		$tag = 'gotpl';
		$replacements = [];
		$offset = 0;
		while ($tagProps = $this->getTag($tag, $content, $offset)) {
			$offset = $tagProps['offset'];
			$tagAttributes = $this->getAttributes($tagProps['tag']);

			$tagContent = '';
			if (!empty($attributes[$tagAttributes['if'] ?? ''])) {
				$startPos = strpos($tagProps['tag'], $this->closeTagSymbol);
				$tagContent = substr($tagProps['tag'], $startPos + strlen($this->closeTagSymbol));
				$tagContent = substr($tagContent, 0, strlen($tagContent) - strlen($this->openTagSymbol . '/' . $tag . $this->closeTagSymbol));
				// the old templates left conditions in a condition as they were
				$tagContent = $this->parseConditions($tagContent, $attributes);
			}
			$replacements[] = [$tagProps['tag'], $tagContent];
		}

		foreach ($replacements as $replacement) {
			$content = str_replace('<br>' . $replacement[0], $replacement[1], $content);
			$content = str_replace('<br/>' . $replacement[0], $replacement[1], $content);
			$content = str_replace('<br />' . $replacement[0], $replacement[1], $content);
			$content = str_replace($replacement[0], $replacement[1], $content);
		}

		return $content;
	}

	/**
	 * The next condition with its content, with the conditions in it
	 *
	 * @return array{tag: string, offset: int}|false
	 */
	private function getTag(string $tag, string $content, int $offset = 0): array|false
	{
		$startPos = strpos($content, $this->openTagSymbol . $tag, $offset);
		if ($startPos === false) {
			return false;
		}
		$endPos = $this->getEndPos($tag, $content, $startPos);
		$subStartPos = strpos($content, $this->openTagSymbol . $tag, $startPos + strlen($this->openTagSymbol . $tag));

		if ($subStartPos !== false) {
			$subEndPos = $endPos;
			while ($subStartPos !== false && $subEndPos !== false && $subStartPos < $subEndPos) {
				$subEndPos = $this->getEndPos($tag, $content, $subEndPos);
				$subStartPos = strpos($content, $this->openTagSymbol . $tag, $subStartPos + strlen($this->openTagSymbol . $tag));
				if ($subEndPos) {
					$endPos = $subEndPos;
				}
			}
		}
		if ($endPos === false) {
			return false;
		}
		$length = $endPos - $startPos;
		return ['tag' => substr($content, $startPos, $length), 'offset' => $startPos + $length];
	}

	private function getEndPos(string $tag, string $content, int $offset = 0): int|false
	{
		$endPos = strpos($content, $this->openTagSymbol . '/' . $tag . $this->closeTagSymbol, $offset);
		if ($endPos !== false) {
			$endPos += strlen($this->openTagSymbol . '/' . $tag . $this->closeTagSymbol);
		}
		return $endPos;
	}

	/**
	 * The attributes of the opening tag, like ["if" => "contact:first_name"]
	 *
	 * @return array<string, string>
	 */
	private function getAttributes(string $tag): array
	{
		$end = strpos($tag, $this->closeTagSymbol);
		$open = $end === false ? $tag : substr($tag, 0, $end);
		preg_match_all('/([a-z]+)\s*=\s*"([^"]*)"/i', $open, $matches, PREG_SET_ORDER);
		$attributes = [];
		foreach ($matches as $m) {
			$attributes[strtolower($m[1])] = trim($m[2]);
		}
		return $attributes;
	}
}
