<?php


namespace Bitrix\Disk;


use Bitrix\Disk\Config\Feature\DockedUploaderFlag;
use Bitrix\Disk\Config\Feature\DockedUploaderPortalFlag;
use Bitrix\Disk\Config\Feature\AuditLog;
use Bitrix\Disk\Config\Feature\BoardDiscussInChatFlag;
use Bitrix\Disk\Config\Feature\BoardIndex;
use Bitrix\Disk\Config\Feature\DeferredBoardSave;
use Bitrix\Disk\Document\BitrixHandler;
use Bitrix\Disk\Document\LocalDocumentController;
use Bitrix\Disk\Document\Office365Handler;
use Bitrix\Disk\Document\OneDriveHandler;
use Bitrix\Disk\Document\OnlyOffice\OnlyOfficeHandler;
use Bitrix\Disk\Document\Vibeoffice;
use Bitrix\Disk\Document\Vibeoffice\VibeofficeHandler;
use Bitrix\Disk\Integration\Bitrix24Manager;
use Bitrix\Disk\Internal\Enum\CustomServerTypes;
use Bitrix\Disk\Internal\Enum\AuditRetentionPeriod;
use Bitrix\Disk\Internal\Enum\ServersTypesEnum;
use Bitrix\Disk\Internal\Service\Document\OfficeEngineRecognizer;
use Bitrix\Disk\Internal\Service\Environment;
use Bitrix\Disk\Internal\Service\MarkdownRenderService;
use Bitrix\Disk\Internal\Service\Sync\SyncFeatureOption;
use Bitrix\Main\Config\Feature;
use Bitrix\Main\Config\Option;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Loader;
use Bitrix\Main\Type\DateTime;
use Bitrix\Main\UI\Viewer\Transformation\Document;
use Bitrix\Main\UI\Viewer\Transformation\Video;
use Bitrix\Main\Web\Json;
use InvalidArgumentException;

final class Configuration
{
	public const DEFAULT_CACHE_TIME = 60;
	public const DEFAULT_SECONDS_TO_JOIN_VERSION = 300;
	public const REVISION_API       = 8;
	public const OPTION_SECONDS_TO_JOIN_VERSION = 'disk_seconds_to_join_version';
	public const OPTION_ONLYOFFICE_SERVERS_TYPE = 'disk_onlyoffice_servers_type';
	public const OPTION_ONLYOFFICE_SWITCH_SERVERS_TYPE_STATE = 'disk_onlyoffice_switch_servers_type_state';
	public const OPTION_DEFAULT_VIEWER_CUSTOM_CONFIG_TYPE = 'default_viewer_service_custom_config_type';
	public const OPTION_AUDIT_ENABLED = 'disk_audit_enabled';
	public const OPTION_AUDIT_WAS_EVER_ENABLED = 'disk_audit_was_ever_enabled';
	public const OPTION_AUDIT_RETENTION_PERIOD = 'disk_audit_retention_period';
	public const OPTION_ONLYOFFICE_INTERRUPT_THRESHOLD = 'disk_onlyoffice_interrupt_threshold';
	public const OPTION_ONLYOFFICE_INTERRUPT_AGENT_ENABLED = 'disk_onlyoffice_interrupt_agent_enabled';

	public const DEFAULT_ONLYOFFICE_INTERRUPT_THRESHOLD = 900;

	private static ?bool $isEnabledDocuments = null;

	public static function isEnabledDefaultEditInUf()
	{
		static $isAllow = null;
		if($isAllow === null)
		{
			$isAllow = 'Y' == Option::get(Driver::INTERNAL_MODULE_ID, 'disk_allow_edit_object_in_uf', 'Y');
		}
		return $isAllow;
	}

	public static function isEnabledKeepVersion()
	{
		static $isAllow = null;
		if($isAllow === null)
		{
			$isAllow = 'Y' == Option::get(Driver::INTERNAL_MODULE_ID, 'disk_keep_version', 'Y');
		}
		return $isAllow;
	}

	public static function isEnabledDocuments()
	{
		if(self::$isEnabledDocuments === null)
		{
			self::$isEnabledDocuments = ('Y' == Option::get(Driver::INTERNAL_MODULE_ID, 'documents_enabled', 'N'));
		}

		return self::$isEnabledDocuments;
	}

	/**
	 * Forgets the answer remembered by {@see self::isEnabledDocuments()}, so that the next call reads
	 * the portal option anew. Needed by whoever changes the option within a running process.
	 */
	public static function resetEnabledDocuments(): void
	{
		self::$isEnabledDocuments = null;
	}

	public static function isEnabledMarkdownViewer(): bool
	{
		// The viewer requires Parsedown, which ships with the "ui" module.
		return MarkdownRenderService::isAvailable();
	}

	public static function isUniversalFilePickerEnabled(): bool
	{
		// Note calls this public method; keep it permanently enabled for compatibility.
		return true;
	}

	public static function isSyncRestEnabled(): bool
	{
		return (new SyncFeatureOption())->isEnabled();
	}

	public static function isAuditEnabled(): bool
	{
		return (Option::getRealValue(Driver::INTERNAL_MODULE_ID, self::OPTION_AUDIT_ENABLED, '') ?? 'N') === 'Y';
	}

	public static function getAuditRetentionPeriod(): AuditRetentionPeriod
	{
		return AuditRetentionPeriod::fromStored(
			Option::getRealValue(Driver::INTERNAL_MODULE_ID, self::OPTION_AUDIT_RETENTION_PERIOD, ''),
			ServiceLocator::getInstance()->get(Environment::class)->isCloudPortal(),
		);
	}

	public static function isAuditFeatureEnabled(): bool
	{
		return \Bitrix\Main\Config\Feature::isEnabled(AuditLog::class);
	}

	public static function wasAuditEverEnabled(): bool
	{
		return self::isAuditEnabled()
			|| (Option::getRealValue(
				Driver::INTERNAL_MODULE_ID,
				self::OPTION_AUDIT_WAS_EVER_ENABLED,
				'',
			) ?? 'N') === 'Y';
	}

	public static function isBoardIndexEnabled(): bool
	{
		return Feature::isEnabled(BoardIndex::class);
	}

	public static function isBoardDiscussInChatEnabled(): bool
	{
		return Feature::isEnabled(BoardDiscussInChatFlag::class);
	}

	/**
	 * The decision is the same for the whole portal: a queue worker runs without a user, and the cached
	 * context of the current user would make it depend on whoever ran in the process first.
	 *
	 * @return bool
	 */
	public static function isDeferredBoardSaveEnabled(): bool
	{
		return Feature::isEnabled(DeferredBoardSave::class, new Feature\Context());
	}

	/**
	 * The destination picker is released on both platforms; the method stays public for its callers.
	 *
	 * @return bool
	 */
	public static function isDestinationPickerEnabled(): bool
	{
		return true;
	}

	/**
	 * Tells whether a subtree query may check membership by EXISTS instead of joining the path table.
	 *
	 * The check narrows candidates by the storage of the container first, which holds while an object
	 * keeps the storage of its parent. Should a portal break that, objects disappear from such lists
	 * silently, so the option returns every caller of the mode to the join without a deployment.
	 *
	 * @return bool
	 */
	public static function isEnabledSubtreeCheckByExists(): bool
	{
		return Option::get(Driver::INTERNAL_MODULE_ID, 'disk_enable_subtree_check_by_exists', 'Y') === 'Y';
	}

	/**
	 * Returns maximum size (in bytes) of a markdown file that the viewer renders.
	 * Single source of truth for the markdown render size limit.
	 *
	 * @return int
	 */
	public static function getMaxSizeForMarkdownRender(): int
	{
		return 2097152; // 2 MB
	}

	/**
	 * Length (in seconds) of the sliding window that limits the preview of a Markdown text being edited.
	 * The window is shared by the budget of the subject and by the one of a public link.
	 */
	public static function getMarkdownPreviewRateWindowSeconds(): int
	{
		return self::getPositiveIntOption('disk_markdown_preview_rate_window', 60);
	}

	/**
	 * Calls of the Markdown preview a subject (an employee, or a guest of a link from one address) makes in the window.
	 */
	public static function getMarkdownPreviewRateLimitCalls(): int
	{
		return self::getPositiveIntOption('disk_markdown_preview_rate_calls', 240);
	}

	/**
	 * Bytes of Markdown text a subject (an employee, or a guest of a link from one address) previews in the window.
	 */
	public static function getMarkdownPreviewRateLimitBytes(): int
	{
		return self::getPositiveIntOption('disk_markdown_preview_rate_bytes', 50331648); // 48 MB
	}

	/**
	 * Calls of the Markdown preview all guests of one public link make in the window together.
	 */
	public static function getMarkdownPreviewLinkRateLimitCalls(): int
	{
		return self::getPositiveIntOption('disk_markdown_preview_link_rate_calls', 960);
	}

	/**
	 * Bytes of Markdown text all guests of one public link preview in the window together.
	 */
	public static function getMarkdownPreviewLinkRateLimitBytes(): int
	{
		return self::getPositiveIntOption('disk_markdown_preview_link_rate_bytes', 201326592); // 192 MB
	}

	/**
	 * Size threshold (in bytes of UTF-8, a BOM included) of a Markdown text being edited that the preview renders.
	 * The threshold is never above the render limit {@see getMaxSizeForMarkdownRender()}.
	 */
	public static function getMaxSizeForMarkdownPreview(): int
	{
		return min(
			self::getPositiveIntOption('disk_markdown_preview_max_size', 153600), // 150 KB
			self::getMaxSizeForMarkdownRender(),
		);
	}

	/**
	 * A value that is not a positive integer reads as "not set".
	 */
	private static function getPositiveIntOption(string $name, int $default): int
	{
		$value = Option::get(Driver::INTERNAL_MODULE_ID, $name, '');
		if (!is_numeric($value))
		{
			return $default;
		}

		$value = (int)$value;

		return $value > 0 ? $value : $default;
	}

	public static function isEnabledHtmlEditor(): bool
	{
		return Feature::isEnabled(Public\Features\HtmlEditor::class)
			&& Loader::includeModule('visualeditor')
		;
	}

	/**
	 * Returns maximum size (in bytes) of an html file that the viewer serves.
	 * Single source of truth for the html viewer size limit; checked only when the content is served.
	 *
	 * A non-positive option value would turn the viewer off for every file, including an empty one,
	 * with a "too large" stub, so such a value is read as "no limit set" and falls back to the default.
	 *
	 * @return int
	 */
	public static function getMaxSizeForHtmlViewer(): int
	{
		$defaultMaxSize = 104857600; // 100 MiB
		$maxSize = (int)Option::get(Driver::INTERNAL_MODULE_ID, 'disk_html_viewer_max_size', $defaultMaxSize);

		return $maxSize > 0 ? $maxSize : $defaultMaxSize;
	}

	/**
	 * Extra https hosts a portal may allow for the html viewer's passive subresources, kept for backward
	 * compatibility with the `disk_html_viewer_csp_hosts` option.
	 *
	 * The viewer's CSP now opens every passive resource group to any https origin, so this allowlist is
	 * effectively a no-op: an explicit `https://host` is already covered by `https:`. The strict https-origin
	 * validation (no port, path, wildcard or CSP delimiter) is preserved so a stored value stays a safe
	 * origin should the option be consumed again.
	 *
	 * @return string[] validated `https://host` origins, deduplicated
	 */
	public static function getHtmlViewerAllowedHosts(): array
	{
		$raw = (string)Option::get(Driver::INTERNAL_MODULE_ID, 'disk_html_viewer_csp_hosts', '');
		if ($raw === '')
		{
			return [];
		}

		$hosts = [];
		foreach (preg_split('/[\s,]+/', $raw, -1, PREG_SPLIT_NO_EMPTY) as $host)
		{
			$host = mb_strtolower($host);
			if (preg_match('#^https://[a-z0-9.-]+$#', $host) === 1)
			{
				$hosts[$host] = true;
			}
		}

		return array_keys($hosts);
	}

	public static function isEnabledStorageSizeRestriction()
	{
		static $isAllow = null;
		if($isAllow === null)
		{
			$isAllow = 'Y' == Option::get(Driver::INTERNAL_MODULE_ID, 'disk_restriction_storage_size_enabled', 'N');
		}
		return $isAllow;
	}

	/**
	 * Kill switch for the docked uploader API surface (#11): the server-side gate of the
	 * Queue/BizProc controllers. Off by default; the feature manager caches the value for
	 * the whole hit and drops that cache whenever the flag is switched.
	 */
	public static function isEnabledDockedUploader(): bool
	{
		return Feature::isEnabled(DockedUploaderFlag::class);
	}

	/**
	 * Whether the docked uploader entry point is mounted on the portal pages outside Disk.
	 * Implies {@see self::isEnabledDockedUploader()}: the flag requires the first one.
	 */
	public static function isEnabledDockedUploaderOnPortal(): bool
	{
		return Feature::isEnabled(DockedUploaderPortalFlag::class);
	}

	public static function getVersionLimitPerFile()
	{
		$value = (int)Option::get(Driver::INTERNAL_MODULE_ID, 'disk_version_limit_per_file', 0);

		return $value?: null;
	}

	public static function getSecondsToJoinVersion(): int
	{
		$value = trim((string)Option::get(
			Driver::INTERNAL_MODULE_ID,
			self::OPTION_SECONDS_TO_JOIN_VERSION,
			self::DEFAULT_SECONDS_TO_JOIN_VERSION
		));

		if ($value === '' || preg_match('/^\d+$/', $value) !== 1)
		{
			return self::DEFAULT_SECONDS_TO_JOIN_VERSION;
		}

		return (int)$value;
	}

	public static function isPossibleToShowExternalLinkControl()
	{
		static $isAllow = null;
		if($isAllow === null)
		{
			$isAllow = 'Y' == Option::get(Driver::INTERNAL_MODULE_ID, 'disk_allow_use_external_link', 'Y');
		}
		return $isAllow;
	}

	public static function isEnabledExternalLink()
	{
		return self::isEnabledManualExternalLink();
	}

	public static function isEnabledManualExternalLink()
	{
		static $isAllow = null;
		if($isAllow === null)
		{
			$isAllow =
				static::isPossibleToShowExternalLinkControl() &&
				Bitrix24Manager::isFeatureEnabled('disk_manual_external_link')
			;
		}
		return $isAllow;
	}

	public static function isEnabledAutoExternalLink()
	{
		static $isAllow = null;
		if($isAllow === null)
		{
			$isAllow =
				static::isPossibleToShowExternalLinkControl() &&
				Bitrix24Manager::isFeatureEnabled('disk_auto_external_link')
			;
		}
		return $isAllow;
	}

	public static function isEnabledBoardExternalLink(): bool
	{
		static $isAllow = null;
		if($isAllow === null)
		{
			$isAllow =
				static::isPossibleToShowExternalLinkControl() &&
				Bitrix24Manager::isFeatureEnabled('disk_board_external_link')
			;
		}
		return (bool)$isAllow;
	}

	public static function isEnabledObjectLock()
	{
		static $isAllow = null;
		if($isAllow === null)
		{
			$isAllow = 'Y' == Option::get(Driver::INTERNAL_MODULE_ID, 'disk_object_lock_enabled', 'N');
		}
		return $isAllow;
	}

	public static function shouldAutoLockObjectOnEdit(): bool
	{
		static $isAllow = null;
		if ($isAllow === null)
		{
			$isAllow = 'Y' === Option::get(Driver::INTERNAL_MODULE_ID, 'disk_auto_lock_on_object_edit', 'N');
		}

		return $isAllow;
	}

	public static function shouldAutoUnlockObjectOnSave(): bool
	{
		static $isAllow = null;
		if ($isAllow === null)
		{
			$isAllow = 'Y' === Option::get(Driver::INTERNAL_MODULE_ID, 'disk_auto_release_lock_on_save', 'N');
		}

		return $isAllow;
	}

	public static function getMinutesToAutoReleaseObjectLock(): int
	{
		return (int)Option::get(Driver::INTERNAL_MODULE_ID, 'disk_time_auto_release_object_lock', 0);
	}

	public static function getDocumentServiceCodeForCurrentUser()
	{
		return UserConfiguration::getDocumentServiceCode();
	}

	public static function canCreateFileByCloud()
	{
		static $isAllow = null;
		if($isAllow === null)
		{
			$isAllow = 'Y' == Option::get(Driver::INTERNAL_MODULE_ID, 'disk_allow_create_file_by_cloud', 'Y');
		}
		return $isAllow;
	}

	public static function canAutoConnectSharedObjects()
	{
		return Option::get(
			Driver::INTERNAL_MODULE_ID,
			'disk_allow_autoconnect_shared_objects',
			'N'
		) == 'Y';
	}

	public static function isSuccessfullyConverted()
	{
		return Option::get(
			Driver::INTERNAL_MODULE_ID,
			'successfully_converted',
			false
		) == 'Y';
	}

	public static function getRevisionApi()
	{
		return Option::get(
			Driver::INTERNAL_MODULE_ID,
			'disk_revision_api',
			0
		);
	}

	/**
	 * Returns max file size in bytes.
	 *
	 * @return string
	 * @throws \Bitrix\Main\ArgumentNullException
	 * @throws \Bitrix\Main\ArgumentOutOfRangeException
	 */
	public static function getMaxFileSizeForIndex()
	{
		$maxIntranetFileSize = (int)Option::get("search", "max_file_size", 0);
		$maxDiskFileSize = (int)Option::get(Driver::INTERNAL_MODULE_ID, 'disk_max_file_size_for_index', 1024);

		return min($maxIntranetFileSize * 1024, $maxDiskFileSize * 1024 * 1024);
	}

	/**
	 * Returns max size of index information which we save in b_disk_object.SEARCH_INDEX.
	 *
	 * @return float|int
	 * @throws \Bitrix\Main\ArgumentNullException
	 * @throws \Bitrix\Main\ArgumentOutOfRangeException
	 */
	public static function getMaxIndexSize()
	{
		return Option::get(
			Driver::INTERNAL_MODULE_ID,
			'disk_max_index_size',
			1
		) * 1024 * 1024;
	}

	/**
	 * Returns max size of index information which we save in b_disk_object_extended_index.SEARCH_INDEX.
	 *
	 * @return float|int
	 * @throws \Bitrix\Main\ArgumentNullException
	 * @throws \Bitrix\Main\ArgumentOutOfRangeException
	 */
	public static function getMaxExtendedIndexSize()
	{
		return Option::get(
			Driver::INTERNAL_MODULE_ID,
			'disk_max_extended_index_size',
			1
		) * 1024 * 1024;
	}

	/**
	 * Returns max size of index information which we save in b_disk_object_head_index.SEARCH_INDEX.
	 *
	 * @return float|int
	 * @throws \Bitrix\Main\ArgumentNullException
	 * @throws \Bitrix\Main\ArgumentOutOfRangeException
	 */
	public static function getMaxHeadIndexSize()
	{
		return Option::get(
			Driver::INTERNAL_MODULE_ID,
			'disk_max_extended_index_size',
			0.001
		) * 1024 * 1024;
	}

	public static function allowIndexFiles()
	{
		return Option::get(
			Driver::INTERNAL_MODULE_ID,
			'disk_allow_index_files',
			'Y'
		) == 'Y';
	}

	public static function allowFullTextIndex()
	{
		return true;
	}

	public static function allowUseExtendedFullText()
	{
		return Option::get(
			Driver::INTERNAL_MODULE_ID,
			'disk_allow_use_extended_fulltext',
			'N'
		) == 'Y';
	}

	public static function getDefaultViewerServiceCode($useCache = true)
	{
		static $service = null;
		if ($service !== null && $useCache)
		{
			return $service;
		}

		$service = Option::get(Driver::INTERNAL_MODULE_ID, 'default_viewer_service', BitrixHandler::getCode());

		return $service;
	}

	public static function setDefaultViewerService(string $code): void
	{
		Option::set(Driver::INTERNAL_MODULE_ID, 'default_viewer_service', $code);
	}

	/** Checks the saved custom server selection without contacting that server. */
	public static function isCustomServerSaved(): bool
	{
		return self::getDefaultViewerServiceCode(false) === OnlyOfficeHandler::getCode()
			&& self::getDefaultViewerCustomConfigType() !== null;
	}

	public static function setDefaultViewerCustomConfigType(CustomServerTypes $type): void
	{
		Option::set(
			moduleId: Driver::INTERNAL_MODULE_ID,
			name: self::OPTION_DEFAULT_VIEWER_CUSTOM_CONFIG_TYPE,
			value: $type->value,
		);
	}

	public static function getDefaultViewerCustomConfigType(): ?CustomServerTypes
	{
		$defaultViewerCustomConfigType = Option::get(
			moduleId: Driver::INTERNAL_MODULE_ID,
			name: self::OPTION_DEFAULT_VIEWER_CUSTOM_CONFIG_TYPE,
		);

		if ($defaultViewerCustomConfigType === '')
		{
			return null;
		}

		return CustomServerTypes::tryFrom($defaultViewerCustomConfigType);
	}

	public static function removeDefaultViewerCustomConfigType(): void
	{
		Option::delete(
			moduleId: Driver::INTERNAL_MODULE_ID,
			filter: ['name' => self::OPTION_DEFAULT_VIEWER_CUSTOM_CONFIG_TYPE],
		);
	}

	/**
	 * @deprecated
	 * @return bool
	 * @throws \Bitrix\Main\ArgumentNullException
	 * @throws \Bitrix\Main\ArgumentOutOfRangeException
	 */
	public static function allowDocumentTransformation()
	{
		return Option::get(
				Driver::INTERNAL_MODULE_ID,
				'disk_allow_document_transformation',
				'N'
			) == 'Y';
	}

	public static function getMaxSizeForDocumentTransformation()
	{
		$documentTransformation = new Document();

		return $documentTransformation->getInputMaxSize();
	}

	/**
	 * @deprecated
	 * @return bool
	 * @throws \Bitrix\Main\ArgumentNullException
	 * @throws \Bitrix\Main\ArgumentOutOfRangeException
	 */
	public static function allowVideoTransformation()
	{
		return Option::get(
				Driver::INTERNAL_MODULE_ID,
				'disk_allow_video_transformation',
				'N'
			) == 'Y';
	}

	/**
	 * Returns maximum size (in bytes) of video files that could be transformed.
	 *
	 * @return int
	 */
	public static function getMaxSizeForVideoTransformation()
	{
		$videoTransformation = new Video();

		return $videoTransformation->getInputMaxSize();
	}

	public static function allowTransformFilesOnOpen()
	{
		static $allow = null;
		if ($allow !== null)
		{
			return $allow;
		}
		$allow = Option::get(
				Driver::INTERNAL_MODULE_ID,
				'disk_transform_files_on_open',
				'N'
			) == 'Y';

		return $allow;
	}

	public static function getFileVersionTtl(): int
	{
		$dayLimit = Bitrix24Manager::getFeatureVariable('disk_file_history_ttl');
		if ($dayLimit !== null)
		{
			return (int)$dayLimit;
		}

		return (int)Option::get(Driver::INTERNAL_MODULE_ID, 'disk_file_history_ttl', -1);
	}

	public static function getTrashCanTtl(): int
	{
		$ttl = Bitrix24Manager::getFeatureVariable('disk_trashcan_ttl');
		if ($ttl !== null)
		{
			return (int)$ttl;
		}

		return (int)Option::get(Driver::INTERNAL_MODULE_ID, 'disk_trashcan_ttl', -1);
	}

	public static function setOnlyOfficeServersType(ServersTypesEnum $serversType): void
	{
		Option::set(
			moduleId: Driver::INTERNAL_MODULE_ID,
			name: self::OPTION_ONLYOFFICE_SERVERS_TYPE,
			value: $serversType->value,
		);
	}

	public static function getOnlyOfficeServersType(): ServersTypesEnum
	{
		$optionServersType = Option::get(
			moduleId: Driver::INTERNAL_MODULE_ID,
			name: self::OPTION_ONLYOFFICE_SERVERS_TYPE,
			default: null,
		);

		// if option doesn't exist, default - regular
		if (!is_string($optionServersType))
		{
			return ServersTypesEnum::Regular;
		}

		if (is_null($serversType = ServersTypesEnum::tryFrom($optionServersType)))
		{
			throw new InvalidArgumentException(
				message: "Invalid value \"$optionServersType\" for option"
				. " \"" . self::OPTION_ONLYOFFICE_SERVERS_TYPE . "\""
			);
		}

		return $serversType;
	}

	public static function isEnabledVibeofficeAutomaticEditMode(): bool
	{
		return Option::get(Driver::INTERNAL_MODULE_ID, 'disk_vibeoffice_auto_edit_mode') === 'Y';
	}

	/**
	 * Seconds of silence after which an editing session of OnlyOffice counts as interrupted.
	 */
	public static function getOnlyOfficeInterruptThreshold(): int
	{
		$threshold = (int)Option::get(
			moduleId: Driver::INTERNAL_MODULE_ID,
			name: self::OPTION_ONLYOFFICE_INTERRUPT_THRESHOLD,
			default: self::DEFAULT_ONLYOFFICE_INTERRUPT_THRESHOLD,
		);

		return $threshold > 0 ? $threshold : self::DEFAULT_ONLYOFFICE_INTERRUPT_THRESHOLD;
	}

	public static function isOnlyOfficeInterruptAgentEnabled(): bool
	{
		return Option::get(
			moduleId: Driver::INTERNAL_MODULE_ID,
			name: self::OPTION_ONLYOFFICE_INTERRUPT_AGENT_ENABLED,
			default: 'Y',
		) === 'Y';
	}

	public static function storeStateForOnlyofficeSwitchServersType(array $state): void
	{
		$state['dateTime'] = $state['dateTime']->format(DATE_ATOM);

		Option::set(
			moduleId: Driver::INTERNAL_MODULE_ID,
			name: self::OPTION_ONLYOFFICE_SWITCH_SERVERS_TYPE_STATE,
			value: Json::encode($state),
		);
	}

	public static function getStateForOnlyofficeSwitchServersType(): ?array
	{
		$serializedState = Option::get(
			moduleId: Driver::INTERNAL_MODULE_ID,
			name: self::OPTION_ONLYOFFICE_SWITCH_SERVERS_TYPE_STATE,
			default: null,
		);

		if (!is_string($serializedState))
		{
			return null;
		}

		$state = Json::decode($serializedState);
		$state['dateTime'] = DateTime::createFromPhp(new \DateTime($state['dateTime']));

		return $state;
	}

	public static function deleteStateForOnlyofficeSwitchServersType(): void
	{
		Option::delete(
			moduleId: Driver::INTERNAL_MODULE_ID,
			filter: ['name' => self::OPTION_ONLYOFFICE_SWITCH_SERVERS_TYPE_STATE],
		);
	}

	public static function getCustomServers(): ?array
	{
		return Configuration::getFromSettings('customServers');
	}

	public static function getCustomServersRegions(): ?array
	{
		return Configuration::getFromSettings('customServersRegions');
	}

	public static function getVersionMatchers(): ?array
	{
		return Configuration::getFromSettings('versionMatchers');
	}

	protected static function getFromSettings(string $key): mixed
	{
		return \Bitrix\Main\Config\Configuration::getInstance('disk')->get($key);
	}
}

/**
 * Class UserConfiguration
 * Represents configuration for current user
 * @package Bitrix\Disk
 */
final class UserConfiguration
{
	public static function resetDocumentServiceCode(): void
	{
		$userSettings = \CUserOptions::getOption(
			Driver::INTERNAL_MODULE_ID,
			'doc_service',
			[
				'default' => '',
				'primary' => '',
				'was_reset_to_onlyoffice' => '',
				'was_reset' => '',
			]
		);

		$wasResetToOnlyOffice = $userSettings['was_reset_to_onlyoffice'] ?? '';

		$wasReset = null;
		if (isset($userSettings['was_reset']) && is_int($userSettings['was_reset']))
		{
			$wasReset = (int)$userSettings['was_reset'];
		}

		self::setDocumentServiceOptions('', '', $wasResetToOnlyOffice, $wasReset);
	}

	private static function setDocumentServiceOptions(string $default, string $primary, string $wasResetToOnlyOffice = 'N', int $wasReset = null): void
	{
		\CUserOptions::setOption(
			Driver::INTERNAL_MODULE_ID,
			'doc_service',
			[
				'default' => $default,
				'primary' => $primary,
				'was_reset_to_onlyoffice' => $wasResetToOnlyOffice,
				'was_reset' => $wasReset ?? '',
			]
		);
	}

	public static function resetDocumentServiceForAllUsers(): void
	{
		Option::set(Driver::INTERNAL_MODULE_ID, 'reset_user_edit_service', time());
	}

	public static function getDocumentServiceCode()
	{
		global $USER;
		// Remembered per user: the current user may change within a process.
		static $services = [];

		if (!($USER instanceof \CUser) || !$USER->getId())
		{
			return null;
		}

		$userId = (int)$USER->getId();
		if (isset($services[$userId]))
		{
			return $services[$userId];
		}

		$userSettings = \CUserOptions::getOption(
			Driver::INTERNAL_MODULE_ID,
			'doc_service',
			[
				'default' => '',
				'primary' => '',
				'was_reset_to_onlyoffice' => '',
				'was_reset' => '',
			]
		);

		$defaultService = $userSettings['default'] ?? '';
		$primaryService = $userSettings['primary'] ?? '';
		$wasResetToOnlyOffice = $userSettings['was_reset_to_onlyoffice'] ?? '';
		$wasReset = $userSettings['was_reset'] ?? '';

		if (!$wasResetToOnlyOffice && Option::get(Driver::INTERNAL_MODULE_ID, 'reset_user_edit_service_to_onlyoffice', 'N') === 'Y')
		{
			self::setDocumentServiceOptions(OnlyOfficeHandler::getCode(), '', 'Y');
		}

		$timeWhenResetStart = Option::get(Driver::INTERNAL_MODULE_ID, 'reset_user_edit_service', 'N');
		if ($timeWhenResetStart !== 'N' && $timeWhenResetStart > $wasReset)
		{
			self::setDocumentServiceOptions('', '', 'N', $timeWhenResetStart);
		}

		// The choice of a user is not bound to a file, while VibeOffice narrowed to the pilot projects opens
		// only their files. Without OnlyOffice to open the rest the office editor is not offered as the choice,
		// and the choice falls back to another service, as before VibeOffice.
		$isOfficeEditorAvailable =
			OnlyOfficeHandler::isEnabled()
			|| (VibeofficeHandler::isEnabled() && Vibeoffice\Feature::isEnabledForContext(null))
		;
		$isPrimaryOfficeEditor = is_string($primaryService) && OfficeEngineRecognizer::isEntryCode($primaryService);

		if ($isPrimaryOfficeEditor && $isOfficeEditorAvailable)
		{
			$services[$userId] = OnlyOfficeHandler::getCode();

			return $services[$userId];
		}
		if (!$primaryService && $isOfficeEditorAvailable)
		{
			$defaultHandlerForView = Driver::getInstance()->getDocumentHandlersManager()->getDefaultHandlerForView();
			if (OfficeEngineRecognizer::isOfficeEngine($defaultHandlerForView))
			{
				$services[$userId] = OnlyOfficeHandler::getCode();

				return $services[$userId];
			}
		}
		if ($isPrimaryOfficeEditor && !$isOfficeEditorAvailable)
		{
			$primaryService = '';
		}

		$serviceCode = $primaryService ?: $defaultService;
		// OneDrive is not registered on the cloud, the saved choice keeps working through Office365.
		if (
			$serviceCode === OneDriveHandler::getCode()
			&& ServiceLocator::getInstance()->get(Environment::class)->isCloudPortal()
		)
		{
			$serviceCode = Office365Handler::getCode();
		}
		$services[$userId] = $serviceCode;

		return $services[$userId];
	}

	public static function isSetLocalDocumentService(): bool
	{
		return LocalDocumentController::isLocalService(self::getDocumentServiceCode());
	}
}
