<?php

namespace go\modules\community\documentserver\model;

use go\core;

class Settings extends core\Settings
{
    /**
     * @var string
     */
    public string $documentServerUrl = '';

    /**
     * @var int
     */
    public int $documentServerTimeout = 120;

    /**
     * @var string
     */
    public string $documentServerSecret = '';

    /**
     * Customisation
     */

    /**
     * @var bool
     */
    public bool $customizationChat = false;

    /**
     * @var bool
     */
    public bool $customizationCommentAuthorOnly = false;

    /**
     * @var bool
     */
    public bool $customizationComments = false;

    /**
     * @var bool
     */
    public bool $customizationCompactHeader = false;

    /**
     * @var bool
     */
    public bool $customizationCompactToolbar = false;

    /**
     * @var bool
     */
    public bool $customizationCompatibleFeatures = false;

    /**
     * @var string
     */
    public string $customizationFeedback = 'https://www.group-office.com/support/index';

    /**
     * @var bool
     */
    public bool $customizationAutoSave = true;

    /**
     * @var bool
     */
    public bool $customizationForceSave = false;

    /**
     * @var bool
     */
    public bool $customizationHelp = false;

    /**
     * @var bool
     */
    public bool $customizationHideRightMenu = false;

    /**
     * @var bool
     */
    public bool $customizationMacros = false;

    /**
     * @var string
     */
    public string $customizationMacrosMode = 'warn';

    /**
     * @var bool
     */
    public bool $customizationMentionShare = true;

    /**
     * @var bool
     */
    public bool $customizationPlugins = true;

    /**
     * @var string
     */
    public string $customizationReviewDisplay = 'markup';

    /**
     * @var bool
     */
    public bool $customizationShowReviewChanges = false;

    /**
     * @var bool
     */
    public bool $customizationSpellcheck = true;

    /**
     * @var bool
     */
    public bool $customizationToolbarNoTabs = false;

    /**
     * @var string
     */
    public string $customizationUnit = 'cm';

    /**
     * @var int
     */
    public int $customizationZoom = 100;

    public string $authorizationHeader = 'Authorization';

    /**
     * The API key and secrets are never sent to the client
     */
    protected static function writeOnlyProperties(): array
    {
        return ['documentServerSecret'];
    }

    /**
     * Minimum length in bytes of the JWT secret. The JWT library refuses shorter HS256 keys, and the signed editor
     * config is sent to the browser, so a short secret could be found by trying all of them.
     */
    public const MIN_SECRET_LENGTH = 32;

    /**
     * Refuses a new JWT secret that is too short
     *
     * Only a changed secret is checked, so a short secret in the configuration file doesn't block saving the other
     * settings. It's refused when it's used, see {@see jwtSecret()}.
     *
     * @throws core\exception\UserMessage
     */
    public function save(): bool
    {
        if ($this->isModified('documentServerSecret') && !self::isValidSecret($this->documentServerSecret)) {
            throw new core\exception\UserMessage(self::secretTooShortMessage());
        }

        return parent::save();
    }

    /**
     * The JWT secret to sign and verify the requests of the document server with
     *
     * @throws core\exception\UserMessage When the secret is too short to use
     */
    public function jwtSecret(): string
    {
        if (!self::isValidSecret($this->documentServerSecret)) {
            throw new core\exception\UserMessage(self::secretTooShortMessage());
        }

        return $this->documentServerSecret;
    }

    /**
     * An empty secret turns JWT off, any other secret needs at least {@see MIN_SECRET_LENGTH} bytes
     */
    private static function isValidSecret(string $secret): bool
    {
        return $secret === '' || strlen($secret) >= self::MIN_SECRET_LENGTH;
    }

    private static function secretTooShortMessage(): string
    {
        return str_replace(
            '{length}',
            (string) self::MIN_SECRET_LENGTH,
            go()->t("The server secret must be at least {length} characters long. Set the same longer secret on the document server.", "community", "documentserver")
        );
    }
}