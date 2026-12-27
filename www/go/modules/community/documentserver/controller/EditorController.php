<?php

namespace go\modules\community\documentserver\controller;

use Firebase\JWT\JWT;
use GO\Base\Model\Setting;
use go\core\App;
use go\core\fs\Blob;
use go\core\http\Request;
use go\core\http\Response;
use go\core\model\Acl;
use go\core\model\Module;
use go\core\webclient\CSP;
use go\core\Controller;
use go\core\model\User;
use go\core\util\ActiveItem;
use go\modules\community\documentserver\model\EditorTheme;
use go\core\webclient\Extjs3;
use go\modules\community\documentserver\agent\AgentService;
use go\modules\community\documentserver\model\Document;
use go\modules\community\documentserver\model\EditSession;
use go\modules\community\documentserver\model\FileToken;
use go\modules\community\documentserver\Module as DocumentServerModule;
use go\modules\community\documentserver\model\Settings;
use go\modules\community\files\service\FilesService;

class EditorController extends Controller
{
	/**
	 * @apiPermission Read permission on the file. The document is only editable with write permission on the file and the "mayEdit" right of the documentserver module.
	 * @param $fileId
	 * @throws \GO\Base\Exception\AccessDenied
	 * @throws \go\core\http\Exception
	 */
	public function openFile($fileId)
	{
		try {
			$fileRecord = FilesService::get()->getFile((int) $fileId);
		} catch (\go\core\exception\NotFound) {
			\go\core\http\Response::get()->setStatus(404, 'Not Found');
			throw new \go\core\http\Exception(404);
		} catch (\go\core\exception\Forbidden) {
			\go\core\http\Response::get()->setStatus(403, 'Forbidden');
			throw new \go\core\http\Exception(403);
		}

		//permissions

		//Module edit permission is required to edit files
		$mod = Module::findByName("community", "documentserver");

		$canEdit = Document::canEditDocument($fileRecord) && !$fileRecord->isTemporary && FilesService::get()->permissionLevel($fileRecord->id) >= Acl::LEVEL_WRITE && $mod->getUserRights()->mayEdit;

		$editorsMode = self::editorsMode($canEdit, $fileRecord->isLockedForCurrentUser() && $fileRecord->lock->id !== DocumentServerModule::LOCK_ID);

		//detect devicce
		$mobileDetect = new \go\modules\community\documentserver\model\MobileDetect();
		$viewType = 'desktop';
		if ($mobileDetect->isTablet()) {
			$viewType = 'mobile';
		}

		$authState = App::get()->getAuthState();
		$userEntity = $authState->getUser();

		// So AI assistants know which document "this document" is. The editor page sets it again when it's shown.
		ActiveItem::set((int) $userEntity->id, AgentService::ACTIVE_ITEM_ENTITY, ['fileId' => (int) $fileRecord->id], $fileRecord->name);

		// Everyone who opens the file while it's open in the editor gets the key of the same session
		$session = EditSession::openForFile($fileRecord);
		$key = $session->docKey;

		$fileDownloadUrl = DocumentServerModule::documentServerUrl(FileToken::PURPOSE_DOWNLOAD, $fileRecord->id, $userEntity->id, $session->id);

		$autoSave = (bool)Settings::get()->customizationAutoSave;



		$config = [
			"type" => $viewType,
			"documentType" => Document::getDocumentType($fileRecord),
			"document" => [
				"title" => $fileRecord->name,
				"url" => $fileDownloadUrl,
				"fileType" => $fileRecord->extension(),
				"key" => $key,
				"info" => [
					"owner" => $fileRecord->ownerId ? (User::findById($fileRecord->ownerId, ['id', 'displayName'])?->displayName ?? '') : '',
					"uploaded" => $fileRecord->modifiedAt->format('c'),
				],
				"permissions" => self::filePermissions($canEdit, $editorsMode)
			],
			"editorConfig" => [
				"actionLink" => null,
				"mode" => $editorsMode,
				"lang" => $userEntity->language,
//                "region" => 'en-US',
//                "location" => "",
				"callbackUrl" => DocumentServerModule::documentServerUrl(FileToken::PURPOSE_CALLBACK, $fileRecord->id, $userEntity->id, $session->id) . '&type=track',
				"user" => [
					"id" => (string)$userEntity->id, //Has to be string! Very important for the document server to function
					"name" => $userEntity->displayName,
				],

				"coEditing" => [
					"mode" => !$autoSave ? "strict" : "fast", //perhaps this could be also configurable (fast or strict mode when autosave is true)
					"change" => true

				],
				"customization" => self::customization($userEntity, $autoSave)
			],
		];

		// The AI assistant of the user can work in the document through a plugin in their editor. Not for users who may
		// not use AI assistants: their editor would wait for jobs that can't come.
		$assistant = in_array($config['documentType'], [AgentService::WORD, AgentService::CELL, AgentService::SLIDE], true) && AgentService::isAvailable();
		if ($assistant) {
			$config['editorConfig']['plugins'] = AgentService::editorPlugins();
		}

		go()->debug("Config is generated for: $fileId (" . $fileRecord->version . ") with key $key");

		$this->render($config, $userEntity, $assistant ? [
			'fileId' => (string) $fileRecord->id,
			'activeItem' => [
				'entity' => AgentService::ACTIVE_ITEM_ENTITY,
				'id' => ['fileId' => (int) $fileRecord->id],
				'title' => $fileRecord->name
			],
			'apiUrl' => go()->getAuthState()->getApiUrl(),
			'sseUrl' => go()->getAuthState()->getEventSourceUrl(),
			'csrfToken' => go()->getAuthState()->getToken()->CSRFToken,
			'timeout' => AgentService::TAB_TIMEOUT - 2
		] : null);
	}

	/**
	 * The mode the editor opens a file in: "view" for a user who may not change it, or while somebody else locked it
	 *
	 * The document server gets it in the signed config and goes by it. In "edit" mode it also takes comments, tracked
	 * changes and filled in forms from a user without the "edit" permission.
	 */
	public static function editorsMode(bool $canEdit, bool $lockedByAnother): string
	{
		return $canEdit && !$lockedByAnother ? 'edit' : 'view';
	}

	/**
	 * What the user may do with a file in the editor, see "document.permissions" of the document server
	 *
	 * @param bool $canEdit Whether the user may change the file
	 * @param string $editorsMode {@see editorsMode()}
	 * @return array<string, bool>
	 */
	public static function filePermissions(bool $canEdit, string $editorsMode): array
	{
		$edit = $canEdit && $editorsMode === 'edit';

		return [
			"chat" => (bool) Settings::get()->customizationChat,
			"copy" => true,
			"comment" => $edit,
			"download" => true,
			"edit" => $canEdit,
			"fillForms" => $edit,
			"modifyFilter" => true,
			"modifyContentControl" => true,
			"review" => $edit
		];
	}

	/**
	 * The editor for a blob, like an e-mail attachment or the value of an attachment field. It opens read-only: there's
	 * no file to save the changes to.
	 *
	 * @apiPermission Checked in EditorController::blobConfig(): read permission on the blob
	 * @apiReadOnly
	 * @param string $blobId
	 * @throws \go\core\http\Exception 404 when the blob doesn't exist, the user may not read it, or the editor can't open it
	 */
	public function openBlob($blobId)
	{
		$name = Request::get()->getQueryParam('name');
		$config = self::blobConfig((string) $blobId, is_string($name) ? $name : null);
		if (!$config) {
			if (!headers_sent()) {
				Response::get()->setStatus(404, 'Not Found');
			}
			throw new \go\core\http\Exception(404);
		}

		// "Save copy as" saves the document as a file in a folder of the files module, and opens that file to edit it
		$this->render($config, App::get()->getAuthState()->getUser(), null, Module::isAvailableFor('legacy', 'files'), true);
	}

	/**
	 * The editor config that shows a blob read-only
	 *
	 * It has no callback URL, and the download URL has a token that only works for this blob, so nothing can be saved.
	 *
	 * @param string $blobId
	 * @param string|null $name The file name to show, like the name of the attachment. The name of the blob when not
	 *   given. Its extension decides which editor opens.
	 * @return array|null Null when the blob doesn't exist, the current user may not read it, or the editor can't open it
	 */
	public static function blobConfig(string $blobId, ?string $name = null): ?array
	{
		$blob = Blob::findReadable($blobId);
		if (!$blob) {
			return null;
		}

		$name = basename(str_replace('\\', '/', trim((string) $name)));
		if ($name === '') {
			$name = (string) $blob->name;
		}
		$extension = strtolower(pathinfo($name, PATHINFO_EXTENSION));
		$documentType = Document::documentTypeForExtension($extension);
		if ($documentType === '') {
			return null;
		}

		$userEntity = App::get()->getAuthState()->getUser();

		$mobileDetect = new \go\modules\community\documentserver\model\MobileDetect();

		return [
			"type" => $mobileDetect->isTablet() ? 'mobile' : 'desktop',
			"documentType" => $documentType,
			"document" => [
				"title" => $name,
				"url" => DocumentServerModule::blobDownloadUrl($blob->id, $userEntity->id),
				"fileType" => $extension,
				// The content of a blob never changes, so everyone who opens it shares the converted document. The
				// extension is part of it, because it decides how the content is read.
				"key" => 'blob-' . $blob->id . '-' . $extension,
				"info" => [
					"owner" => '',
					"uploaded" => $blob->createdAt->format('c'),
				],
				"permissions" => [
					"chat" => false,
					"copy" => true,
					"comment" => false,
					"download" => true,
					"edit" => false,
					"fillForms" => false,
					"modifyFilter" => false,
					"modifyContentControl" => false,
					"review" => false
				]
			],
			"editorConfig" => [
				"actionLink" => null,
				"mode" => 'view',
				"lang" => $userEntity->language,
				"user" => [
					"id" => (string)$userEntity->id, //Has to be string! Very important for the document server to function
					"name" => $userEntity->displayName,
				],
				"customization" => self::customization($userEntity, false)
			],
		];
	}

	/**
	 * The "customization" of the editor config: the settings of the module and the theme of the user
	 */
	private static function customization(User $user, bool $autoSave): array
	{
		return [
			"uiTheme" => EditorTheme::uiTheme($user->themeColorScheme),
			"chat" => Settings::get()->customizationChat,
			"commentAuthorOnly" => Settings::get()->customizationCommentAuthorOnly,
			"comments" => Settings::get()->customizationComments,
			"compactHeader" => Settings::get()->customizationCompactHeader,
			"compactToolbar" => Settings::get()->customizationCompactToolbar,
			"compatibleFeatures" => Settings::get()->customizationCompatibleFeatures,
			"feedback" => [
				"url" => Settings::get()->customizationFeedback,
				"visible" => true,
			],
			"autosave" => $autoSave,
			"forcesave" => (bool)Settings::get()->customizationForceSave,
			"goback" => [
				"blank" => true,
				"requestClose" => true,
				"text" => App::get()->getSettings()->title,
				"url" => App::get()->getSettings()->URL,
			],
			"help" => Settings::get()->customizationHelp,
			"hideRightMenu" => Settings::get()->customizationHideRightMenu,
			"logo" => [
				"image" => DocumentServerModule::logoUrl(),
				"imageDark" => DocumentServerModule::logoUrl(),
				"imageEmbedded" => DocumentServerModule::logoUrl(),
				"url" => App::get()->getSettings()->URL,
			],
			"macros" => Settings::get()->customizationMacros,
			"macrosMode" => Settings::get()->customizationMacrosMode,
			"mentionShare" => Settings::get()->customizationMentionShare,
			"plugins" => Settings::get()->customizationPlugins,
			"reviewDisplay" => Settings::get()->customizationReviewDisplay,//deprecated
			"showReviewChanges" => Settings::get()->customizationShowReviewChanges,//deprecated
			"review" => [
				"showReviewChanges" => Settings::get()->customizationShowReviewChanges,
				"reviewDisplay" => Settings::get()->customizationReviewDisplay,
			],
			"features" => [
				"spellcheck" => Settings::get()->customizationSpellcheck,
			],
			"spellcheck" => Settings::get()->customizationSpellcheck, //deprecated
			"toolbarNoTabs" => Settings::get()->customizationToolbarNoTabs,
			"unit" => Settings::get()->customizationUnit,
			"zoom" => Settings::get()->customizationZoom,
			"about" => true,
		];
	}

	/**
	 * Send the page with the editor
	 *
	 * @param array $config The editor config. It's signed here for the document server.
	 * @param User $userEntity The current user
	 * @param array|null $assistantConfig The config of the plugin for AI assistants, null without the plugin
	 * @param bool $saveAs Whether "Save copy as" saves to the files module
	 * @param bool $openSavedFile Whether the file that "Save copy as" made opens in this window. For a blob: the
	 *   file can be edited.
	 */
	private function render(array $config, User $userEntity, ?array $assistantConfig, bool $saveAs = true, bool $openSavedFile = false): void
	{
		if (!empty(Settings::get()->documentServerSecret)) {
			$config["token"] = JWT::encode($config, Settings::get()->jwtSecret(), 'HS256');
		}


		CSP::get()->add("frame-src", trim(Settings::get()->documentServerUrl, '/'))
			->add("script-src", trim(Settings::get()->documentServerUrl, '/'));
		Response::get()->sendHeaders();


        ?><!DOCTYPE html>
      <html lang="<?= htmlspecialchars($userEntity->language, ENT_QUOTES) ?>"<?= $userEntity->getTheme() === 'Compact' ? ' class="compact"' : '' ?>>
      <head>
          <meta http-equiv="Content-Type" content="text/html; charset=utf-8"/>
          <meta name="viewport"
                content="width=device-width, initial-scale=1, maximum-scale=1, minimum-scale=1, user-scalable=no, minimal-ui"/>
          <meta name="apple-mobile-web-app-capable" content="yes"/>
          <meta name="mobile-web-app-capable" content="yes"/>
          <link rel="icon" type="image/x-icon"
                href="<?= go()->getSettings()->URL; ?>go/modules/community/documentserver/favicon.ico">
          <title><?= htmlspecialchars($config['document']['title'], ENT_QUOTES | ENT_SUBSTITUTE) ?></title>

          <style type="text/css">
              html {
                  height: 100%;
                  width: 100%;
              }

              body {
                  color: #333;
                  font-family: Arial, Tahoma, sans-serif;
                  font-size: 12px;
                  font-weight: normal;
                  height: 100%;
                  margin: 0;
                  overflow-y: hidden;
                  padding: 0;
                  text-decoration: none;
              }

              form {
                  height: 100%;
              }

              div {
                  margin: 0;
                  padding: 0;
              }
          </style>
          <?= EditorTheme::head($userEntity->themeColorScheme) ?>

				<?php

				$settings['max_rows_list'] = 50;

				$settings['config']['theme'] = \GO::config()->theme;
				$settings['config']['product_name'] = \GO::config()->product_name;
				$settings['config']['host'] = \GO::config()->host;
				$settings['config']['title'] = \GO::config()->title;
				$settings['config']['full_url'] = \GO::config()->full_url;
				$settings['config']['allow_password_change'] = \GO::config()->allow_password_change;
				$settings['config']['allow_profile_edit'] = \GO::config()->allow_profile_edit;
				$settings['config']['max_users'] = \GO::config()->max_users;
				$settings['config']['debug'] = \GO::config()->debug;
				$settings['config']['max_attachment_size'] = \GO::config()->max_attachment_size;
				$settings['config']['max_file_size'] = \GO::config()->max_file_size;
				$settings['config']['help_link'] = \GO::config()->help_link;
				$settings['config']['support_link'] = \GO::config()->support_link;
				$settings['config']['report_bug_link'] = \GO::config()->report_bug_link;
				$settings['config']['nav_page_size'] = intval(\GO::config()->nav_page_size);
				$settings['config']['logoutWhenInactive'] = intval(go()->getSettings()->logoutWhenInactive);
				$settings['config']['tickets_no_email_required'] = \GO::config()->tickets_no_email_required;
				$settings['config']['default_country'] = \GO::config()->default_country;
				$settings['config']['checker_interval'] = (int)\GO::config()->checker_interval;
				$settings['config']['remember_login'] = \GO::config()->remember_login;
				$settings['config']['encode_callto_link'] = \GO::config()->encode_callto_link;
				$settings['config']['login_message'] = \GO::config()->login_message;
				$settings['config']['hideAbout'] = \GO::config()->hideAbout;

				$settings['state_index'] = 'go';
				$settings['language'] = go()->getLanguage()->getIsoCode();
				$settings['show_contact_cf_tabs'] = array();
				$settings['date_format'] = $userEntity->dateFormat;
				$settings['time_format'] = $userEntity->timeFormat;

				$webclient = Extjs3::get();

				$BaseHref = $webclient->getRelativeUrl();
				$baseUrl = $webclient->getBaseUrl();

				$jsModifiedTime = $webclient->getLanguageJS()->getModifiedAt()->format("U");

				$cssMtime = filemtime($webclient->getThemePath() . "/style.css");
				// The Extjs3 theme falls back to Paper. Compact is the "compact" class on the html element, not a theme folder.
				$theme = $webclient->getTheme();

				echo '<link rel="stylesheet" type="text/css" as="style" href="' . $baseUrl . 'views/Extjs3/themes/' . $theme . '/style.css?v=' . $cssMtime . '" media="print, screen">';
				echo '<link rel="stylesheet" type="text/css" as="style" href="' . $baseUrl . 'views/Extjs3/css.php?theme=' . $theme . '&amp;v=' . $cssMtime . '">';
                echo '<link rel="stylesheet" href="' . $baseUrl . 'node_modules/@intermesh/groupoffice-core/dist/' . $webclient->gouiStyleSheet . '?v=' . $cssMtime . '" >';


				echo '<script type="text/javascript" src="' . $baseUrl . 'views/Extjs3/javascript/ext-base-debug.js?mtime=' . $jsModifiedTime . '"></script>';
				echo '<script type="text/javascript" src="' . $baseUrl . 'views/Extjs3/javascript/ext-all-debug.js?mtime=' . $jsModifiedTime . '"></script>';
				echo '<script type="text/javascript" src="' . $baseUrl . 'views/Extjs3/lang.php?lang=' . \go()->getLanguage()->getIsoCode() . '&v=' . $jsModifiedTime . '"></script>';

				?>
          <script type="text/javascript">

						Ext.QuickTips.init();

						Ext.namespace("GO");

						GO.settings = <?php echo json_encode($settings); ?>;
						GO.language = "<?php echo go()->getLanguage()->getIsoCode(); ?>";
						GO.calltoTemplate = '<?php echo \GO::config()->callto_template; ?>';
						GO.calltoOpenWindow = <?php echo \GO::config()->callto_open_window ? "true" : "false"; ?>;

						<?php
						if (isset(\GO::session()->values['security_token'])) {
							echo 'GO.securityToken="' . \GO::session()->values['security_token'] . '";';
						}

						echo 'window.name="' . \GO::getId() . '";';

						if (isset(\GO::session()->values['security_token'])) {
							echo 'Ext.Ajax.extraParams={security_token:"' . \GO::session()->values['security_token'] . '"};';
						}

						echo "Ext.ns('go');";

						echo "go.User = {
                    dateTimeFormat: '" . $userEntity->dateFormat . ' ' . $userEntity->timeFormat . "',
                    dateFormat: '" . $userEntity->dateFormat . "',
                    timeFormat: '" . $userEntity->timeFormat . "',
                }";

						?>


						// Needed for every non-GET request when using the access token as cookie.
						Ext.Ajax.defaultHeaders = {'X-CSRF-Token': "<?= go()->getAuthState()->getToken()->CSRFToken; ?>"};

						Ext.ns('go.modules.community.documentserver');
						Ext.ns('GO.files');

          </script>

          <script type="text/javascript">var BaseHref = '<?php echo $BaseHref; ?>';</script>

				<?php
				$files = [
					'views/Extjs3/javascript/namespaces.js',
					'views/Extjs3/javascript/common.js',
					'views/Extjs3/javascript/DialogListeners.js',
					'go/core/views/extjs3/Translate.js',
					'views/Extjs3/javascript/overrides.js?',
					'go/core/views/extjs3/Modules.js',
					'go/core/views/extjs3/Window.js',
					'go/core/views/extjs3/Element.js',
					'go/core/views/extjs3/util.js',
					'go/core/views/extjs3/util/Format.js',
					'go/core/views/extjs3/namespaces.js',
					'go/core/views/extjs3/Jmap.js',
					'go/core/views/extjs3/data/Store.js',
					'go/core/views/extjs3/data/GroupingStore.js',
					'go/core/views/extjs3/layout/ResponsiveLayout.js',
					'views/Extjs3/javascript/form/Combo.js',
					'views/Extjs3/javascript/form/ComboReset.js',
					'views/Extjs3/javascript/form/ComboBoxMulti.js',
					'go/core/views/extjs3/toolbar/SearchButton.js',
					'views/Extjs3/javascript/base/tree/TreeLoader.js',
					'views/Extjs3/javascript/grids/GridPanel.js',
					'views/Extjs3/javascript/panels/DisplayPanel.js',
					'views/Extjs3/javascript/data/PrefetchProxy.js',
					'views/Extjs3/javascript/data/JsonStore.js',
					'views/Extjs3/javascript/windows/Window.js',
					'views/Extjs3/javascript/windows/ErrorDialog.js',

					'modules/files/TreePanel.js',
					'modules/files/BookmarksGrid.js',
					'modules/files/FilesGrid.js',
					'modules/files/ThumbsPanel.js',
					'modules/files/DnDFileUpload.js',
					'modules/files/NewFolderDialog.js',
					'modules/files/CompressDialog.js',
					'modules/files/FilePropertiesDialog.js',
					'go/modules/community/documentserver/views/extjs3/ext/FilesContextMenu.js',
					'go/modules/community/documentserver/views/extjs3/ext/FileBrowser.js',
					'go/modules/community/documentserver/views/extjs3/ext/SaveAsDialog.js',
				];

				foreach ($files as $file) {
					echo '<script type="text/javascript" src="' . $baseUrl . $file . '?mtime=1578187854"></script>';
				}
				?>

          <script type="text/javascript"
                  src="<?php echo Settings::get()->documentServerUrl ?>/web-apps/apps/api/documents/api.js"></script>
				<?php if ($assistantConfig): ?>
          <script type="text/javascript">
						window.goAssistantConfig = <?= json_encode($assistantConfig, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES) ?>;
          </script>
          <script type="text/javascript" src="<?= htmlspecialchars(AgentService::moduleUrl(), ENT_QUOTES) ?>views/editor/assistant.js?v=<?= filemtime(__DIR__ . '/../views/editor/assistant.js') ?>"></script>
				<?php endif; ?>

          <script type="text/javascript">

						var docEditor;
						var fileName = <?= json_encode($config['document']['title'], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
						var fileType = <?= json_encode($config['document']['fileType'], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;

						var innerAlert = function (message) {
							if (console && console.log)
								console.log(message);
						};

						var onAppReady = function () {
							innerAlert("Document editor ready");
						};

						var onDocumentStateChange = function (event) {
							var title = document.title.replace(/\*$/g, "");
							document.title = title + (event.data ? "*" : "");
						};

						var onRequestEditRights = function () {
							location.href = location.href.replace(RegExp("action=view\&?", "i"), "");
						};

						var onRequestSaveAs = function (event) {

							var saveAsDialog = new go.modules.community.documentserver.SaveAsDialog({
								stateId: 'documentserver-save-as',
								stateful: true,
								openSavedFile: <?= $openSavedFile ? 'true' : 'false' ?>

							});

							saveAsDialog.show({
								fileInfo: {
									name: event.data.title,
									url: event.data.url
								}
							});
						};

						var onError = function (event) {
							if (event)
								innerAlert(event.data);
						};

						var onOutdatedVersion = function (event) {
							location.reload(true);
						};

						var replaceActionLink = function (href, linkParam) {
							var link;
							var actionIndex = href.indexOf("&actionLink=");
							if (actionIndex != -1) {
								var endIndex = href.indexOf("&", actionIndex + "&actionLink=".length);
								if (endIndex != -1) {
									link = href.substring(0, actionIndex) + href.substring(endIndex) + "&actionLink=" + encodeURIComponent(linkParam);
								} else {
									link = href.substring(0, actionIndex) + "&actionLink=" + encodeURIComponent(linkParam);
								}
							} else {
								link = href + "&actionLink=" + encodeURIComponent(linkParam);
							}
							return link;
						}

						var onMakeActionLink = function (event) {
							var actionData = event.data;
							var linkParam = JSON.stringify(actionData);
							docEditor.setActionLink(replaceActionLink(location.href, linkParam));
						};

						var connectEditor = function () {

							var config = <?php echo json_encode($config, JSON_PRETTY_PRINT | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;

							config.width = "100%";
							config.height = "100%";

							config.events = {
								'onAppReady': onAppReady,
								'onDocumentStateChange': onDocumentStateChange,
								'onRequestEditRights': onRequestEditRights,
								'onError': onError,
								'onOutdatedVersion': onOutdatedVersion,
								'onMakeActionLink': onMakeActionLink,
							};

							<?php if ($saveAs): ?>
							config.events.onRequestSaveAs = onRequestSaveAs;
							<?php endif; ?>

							<?php
							/*
														$out = getHistory($fileName, $filetype, $docKey, $fileuri);
														$history = $out[0];
														$historyData = $out[1];
														?>
														<?php if ($history != null && $historyData != null): ?>
														config.events['onRequestHistory'] = function () {
																docEditor.refreshHistory(<?php echo json_encode($history) ?>);
														};
														config.events['onRequestHistoryData'] = function (event) {
																var ver = event.data;
																var histData = <?php echo json_encode($historyData) ?>;
																docEditor.setHistoryData(histData[ver]);
														};
														config.events['onRequestHistoryClose'] = function () {
																document.location.reload();
														};
														<?php endif;*/ ?>

							docEditor = new DocsAPI.DocEditor("iframeEditor", config);
						};

						if (window.addEventListener) {
							window.addEventListener("load", connectEditor);
						} else if (window.attachEvent) {
							window.attachEvent("load", connectEditor);
						}

          </script>
      </head>
      <body>
      <form id="form1">
          <div id="iframeEditor">
          </div>
      </form>
      </body>
      </html>

		<?php
	}
}