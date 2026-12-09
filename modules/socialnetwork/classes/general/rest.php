<?php

use Bitrix\Socialnetwork\Collab\Control\ExternalMembershipValidator;
use Bitrix\Socialnetwork\Collab\Control\ExternalMembershipValidationContext;
use Bitrix\Blog\PostTable;
use Bitrix\Disk\File;
use Bitrix\Intranet\Integration\Templates\Bitrix24\ThemePicker;
use Bitrix\Main\ArgumentException;
use Bitrix\Main\Data\Cache;
use Bitrix\Main\Text\Emoji;
use Bitrix\Main\Type\DateTime;
use Bitrix\Socialnetwork\ComponentHelper;
use Bitrix\Main\Config\Option;
use Bitrix\Main\Loader;
use Bitrix\Main\ObjectNotFoundException;
use Bitrix\Main\ORM\Fields\ExpressionField;
use Bitrix\Rest\RestException;
use Bitrix\Main\ModuleManager;
use Bitrix\Socialnetwork\Helper\Workgroup;
use Bitrix\Socialnetwork\Item\Helper;
use Bitrix\Socialnetwork\Item\UserToGroup;
use Bitrix\Socialnetwork\UserToGroupTable;
use Bitrix\Socialnetwork\Item\Workgroup\Type;
use Bitrix\Socialnetwork\V2\Feature;
use Bitrix\Socialnetwork\V2\Internal\Entity\PrivacyType;
use Bitrix\Socialnetwork\V2\Internal\Entity\Project\ProjectDates;
use Bitrix\Socialnetwork\V2\Public\Command\Project\AddProjectCommand;
use Bitrix\Socialnetwork\V2\Public\Dto\Project\Avatar;
use Bitrix\Socialnetwork\V2\Public\Dto\Project\Project;
use Bitrix\Socialnetwork\Rest\BlogCommentReader;

if (!Loader::includeModule('rest'))
{
	return;
}

class CSocNetLogRestService extends IRestService
{
	public const PERM_DENY = 'D';
	public const PERM_READ = 'R';
	public const PERM_WRITE = 'W';

	private const CURSOR_LIMIT_MAX = 200;

	private static $arAllowedOperations = array('', '!', '<', '<=', '>', '>=', '><', '!><', '?', '=', '!=', '%', '!%', '');

	public static function OnRestServiceBuildDescription(): array
	{
		return array(
			"log" => array(
				"log.blogpost.get" => array("CSocNetLogRestService", "getBlogPost"),
				'log.blogpost.user.get' =>  array('callback' => array(__CLASS__, 'getUserBlogPost'), 'options' => array('private' => true)),
				"log.blogpost.add" => array("CSocNetLogRestService", "addBlogPost"),
				"log.blogpost.update" => array("CSocNetLogRestService", "updateBlogPost"),
				"log.blogpost.share" => array("CSocNetLogRestService", "shareBlogPost"),
				"log.blogpost.delete" => array("CSocNetLogRestService", "deleteBlogPost"),
				"log.blogpost.getusers.important" => array("CSocNetLogRestService", "getBlogPostUsersImprtnt"),
				"log.blogcomment.add" => array("CSocNetLogRestService", "addBlogComment"),
				"log.blogcomment.get" => array("CSocNetLogRestService", "getBlogComment"),
				'log.blogcomment.user.get' =>  array('callback' => array(__CLASS__, 'getUserBlogComment'), 'options' => array('private' => true)),
				"log.blogcomment.delete" => array("CSocNetLogRestService", "deleteBlogComment"),
				'log.comment.user.get' =>  array('callback' => array(__CLASS__, 'getUserLogComment'), 'options' => array('private' => true)),
				"log.comment.delete" => array("CSocNetLogRestService", "deleteLogComment"),
				CRestUtil::EVENTS => array(
					'onLivefeedPostAdd' => self::createEventInfo('socialnetwork', 'OnAfterSocNetLogAdd', array(CSocNetLogBlogPostRestProxy::class, 'processEvent')),
					'onLivefeedPostUpdate' => self::createEventInfo('socialnetwork', 'OnAfterSocNetLogUpdate', array(CSocNetLogBlogPostRestProxy::class, 'processEvent')),
					'onLivefeedPostDelete' => self::createEventInfo('socialnetwork', 'OnSocNetLogDelete', array(CSocNetLogBlogPostRestProxy::class, 'processEvent')),
				),
			),
			"sonet_group" => array(
				"sonet_group.get" => array("CSocNetLogRestService", "getGroup"),
				"sonet_group.create" => array("CSocNetLogRestService", "createGroup"),
				"sonet_group.update" => array("CSocNetLogRestService", "updateGroup"),
				"sonet_group.delete" => array("CSocNetLogRestService", "deleteGroup"),
				"sonet_group.setowner" => array("CSocNetLogRestService", "setGroupOwner"),
				"sonet_group.user.get" => array("CSocNetLogRestService", "getGroupUsers"),
				"sonet_group.user.invite" => array("CSocNetLogRestService", "inviteGroupUsers"),
				"sonet_group.user.request" => array("CSocNetLogRestService", "requestGroupUser"),
				"sonet_group.user.add" => array("CSocNetLogRestService", "addGroupUsers"),
				"sonet_group.user.update" => array("CSocNetLogRestService", "updateGroupUsers"),
				"sonet_group.user.delete" => array("CSocNetLogRestService", "deleteGroupUsers"),
				"sonet_group.user.groups" => array("CSocNetLogRestService", "getUserGroups"),
				"sonet_group.feature.access" => array("CSocNetLogRestService", "getGroupFeatureAccess"),
				"sonet_group_subject.get" => array("CSocNetLogRestService", "getGroupSubject"),
				"sonet_group_subject.add" => array("CSocNetLogRestService", "addGroupSubject"),
				"sonet_group_subject.update" => array("CSocNetLogRestService", "updateGroupSubject"),
				"sonet_group_subject.delete" => array("CSocNetLogRestService", "deleteGroupSubject"),
				CRestUtil::EVENTS => array(
					'onSonetGroupAdd' => self::createEventInfo('socialnetwork', 'OnSocNetGroupAdd', array(CSocNetGroupRestProxy::class, 'processEvent')),
					'onSonetGroupUpdate' => self::createEventInfo('socialnetwork', 'OnSocNetGroupUpdate', array(CSocNetGroupRestProxy::class, 'processEvent')),
					'onSonetGroupDelete' => self::createEventInfo('socialnetwork', 'OnSocNetGroupDelete', array(CSocNetGroupRestProxy::class, 'processEvent')),
					'onSonetGroupSubjectAdd' => self::createEventInfo('socialnetwork', 'OnSocNetGroupSubjectAdd', array(CSocNetGroupSubjectRestProxy::class, 'processEvent')),
					'onSonetGroupSubjectUpdate' => self::createEventInfo('socialnetwork', 'OnSocNetGroupSubjectUpdate', array(CSocNetGroupSubjectRestProxy::class, 'processEvent')),
					'onSonetGroupSubjectDelete' => self::createEventInfo('socialnetwork', 'OnSocNetGroupSubjectDelete', array(CSocNetGroupSubjectRestProxy::class, 'processEvent'))
				),
				CRestUtil::PLACEMENTS => array(
					'SONET_GROUP_DETAIL_TAB' => array()
				),
			)
		);
	}

	public static function createEventInfo($moduleName, $eventName, array $callback): array
	{
		return array($moduleName, $eventName, $callback, array('category' => \Bitrix\Rest\Sqs::CATEGORY_DEFAULT));
	}

	private static function getBlogPostEventId(): array
	{
		static $blogPostEventIdList = null;
		if ($blogPostEventIdList === null)
		{
			$blogPostLivefeedProvider = new \Bitrix\Socialnetwork\Livefeed\BlogPost;
			$blogPostEventIdList = $blogPostLivefeedProvider->getEventId();
		}

		$arEventId = $blogPostEventIdList;
		$arEventIdFullset = array();
		foreach ($arEventId as $eventId)
		{
			$arEventIdFullset = array_merge($arEventIdFullset, CSocNetLogTools::FindFullSetByEventID($eventId));
		}

		return array_unique($arEventIdFullset);
	}

	private static function getBlogCommentEventId(): ?array
	{
		static $blogCommentEventIdList = null;
		if ($blogCommentEventIdList === null)
		{
			$blogCommentLivefeedProvider = new \Bitrix\Socialnetwork\Livefeed\BlogComment;
			$blogCommentEventIdList = $blogCommentLivefeedProvider->getEventId();
		}

		return $blogCommentEventIdList;
	}

	private static function getLogCommentEventId(): ?array
	{
		static $logCommentEventIdList = null;
		if ($logCommentEventIdList === null)
		{
			$logCommentLivefeedProvider = new \Bitrix\Socialnetwork\Livefeed\LogComment;
			$logCommentEventIdList = $logCommentLivefeedProvider->getEventId();
		}

		return $logCommentEventIdList;
	}

	/**
	 * A blank value means the bound has not been given: the selection is not narrowed by it.
	 *
	 * @return int|null timestamp of the bound, null for a bound that has not been given
	 */
	private static function parseWindowBound($value, string $fieldName): ?int
	{
		if ($value === '')
		{
			return null;
		}

		$timestamp = is_string($value) ? strtotime($value) : false;
		if ($timestamp === false)
		{
			throw new RestException(
				"Wrong date format in {$fieldName}",
				RestException::ERROR_ARGUMENT,
				CRestServer::STATUS_WRONG_REQUEST
			);
		}

		return $timestamp;
	}

	/**
	 * CSocNetLog::GetList takes a LOG_DATE filter value as user time and shifts it to server time itself,
	 * so the bound has to be given in user time.
	 */
	private static function formatWindowBound(int $timestamp): string
	{
		return ConvertTimeStamp($timestamp + CTimeZone::getOffset(), 'FULL');
	}

	/**
	 * @return array LOG_DATE conditions of the window, to be merged into the selection filter
	 */
	private static function getDateWindowFilter(array $fields): array
	{
		$upperTimestamp = isset($fields['LOG_DATE_TO'])
			? self::parseWindowBound($fields['LOG_DATE_TO'], 'LOG_DATE_TO')
			: null;
		$lowerTimestamp = isset($fields['LOG_DATE_FROM'])
			? self::parseWindowBound($fields['LOG_DATE_FROM'], 'LOG_DATE_FROM')
			: null;

		if (
			$lowerTimestamp !== null
			&& $upperTimestamp !== null
			&& $lowerTimestamp > $upperTimestamp
		)
		{
			throw new RestException(
				'LOG_DATE_FROM is later than LOG_DATE_TO',
				RestException::ERROR_ARGUMENT,
				CRestServer::STATUS_WRONG_REQUEST
			);
		}

		$filter = [];

		if (
			$upperTimestamp !== null
			&& $upperTimestamp < time()
		)
		{
			$filter['<=LOG_DATE'] = self::formatWindowBound($upperTimestamp);
		}

		if ($lowerTimestamp !== null)
		{
			$filter['>=LOG_DATE'] = self::formatWindowBound($lowerTimestamp);
		}

		return $filter;
	}

	private static function getCursorLimit(array $fields): int
	{
		// a non-numeric or non-positive value is treated the same way as a missing one
		$value = $fields['LIMIT'] ?? null;
		$limit = is_numeric($value) ? (int)$value : 0;
		if ($limit <= 0)
		{
			return static::LIST_LIMIT;
		}

		return min($limit, self::CURSOR_LIMIT_MAX);
	}

	/**
	 * A blank value and a zero alike mean the walk starts from the edge of the selection.
	 */
	private static function parseCursorBound($value, string $fieldName): int
	{
		if (
			$value === ''
			|| $value === []
		)
		{
			return 0;
		}

		if (
			!is_numeric($value)
			|| (float)$value < 0
		)
		{
			throw new RestException(
				"Wrong {$fieldName} value",
				RestException::ERROR_ARGUMENT,
				CRestServer::STATUS_WRONG_REQUEST
			);
		}

		return (int)$value;
	}

	/**
	 * @return array{order: array, navParams: array, filter: array} sorting and paging of the chosen mode;
	 *   filter holds the cursor condition and has to be merged into the selection filter
	 */
	private static function getSelectionParams(array $fields, $offset, bool $cursorMode): array
	{
		if (!$cursorMode)
		{
			return [
				'order' => ['LOG_UPDATE' => 'DESC'],
				'navParams' => self::getNavData($offset),
				'filter' => [],
			];
		}

		$navParams = ['nTopCount' => self::getCursorLimit($fields)];

		if (isset($fields['FIRST_ID']))
		{
			$firstId = self::parseCursorBound($fields['FIRST_ID'], 'FIRST_ID');

			return [
				'order' => ['ID' => 'ASC'],
				'navParams' => $navParams,
				'filter' => $firstId > 0 ? ['>ID' => $firstId] : [],
			];
		}

		$lastId = self::parseCursorBound($fields['LAST_ID'], 'LAST_ID');

		return [
			'order' => ['ID' => 'DESC'],
			'navParams' => $navParams,
			'filter' => $lastId > 0 ? ['<ID' => $lastId] : [],
		];
	}

	/**
	 * Returns published blog posts of the livefeed the current user has access to.
	 *
	 * @param array $fields selection parameters:
	 *   POST_ID, LOG_RIGHTS narrow the selection to a single post or to right codes;
	 *   LOG_DATE_FROM, LOG_DATE_TO are window bounds in user time, ISO-8601, a blank bound means a missing
	 *   one and LOG_DATE_FROM later than LOG_DATE_TO is rejected;
	 *   LAST_ID and FIRST_ID turn the cursor mode on, a zero and a blank value alike open a walk,
	 *   FIRST_ID wins when both are passed;
	 *   LIMIT is the page size of the cursor mode, clamped to CURSOR_LIMIT_MAX, a non-numeric and
	 *   a non-positive value falls back to the default page size.
	 * @param int $n offset of the paged mode, ignored in the cursor mode
	 * @param CRestServer|null $server
	 * @return array posts plus the key next: the offset of the following page in the paged mode, the ID of
	 *   the last read log entry in the cursor mode. Sorting is LOG_UPDATE DESC without a cursor,
	 *   ID DESC with LAST_ID and ID ASC with FIRST_ID.
	 */
	public static function getBlogPost($fields, $n, $server): array
	{
		global $DB, $USER_FIELD_MANAGER, $CACHE_MANAGER;

		$result = array();
		if (!CModule::IncludeModule("blog"))
		{
			return $result;
		}

		$tzOffset = CTimeZone::getOffset();

		$res = CUser::getById(self::getCurrentUserId());
		if ($userFields = $res->Fetch())
		{
			$currentUserIntranet = (
				!empty($userFields["UF_DEPARTMENT"])
				&& is_array($userFields["UF_DEPARTMENT"])
				&& (int)$userFields["UF_DEPARTMENT"][0] > 0
			);

			$extranetSiteId = self::getExtranetSiteId();

			if (
				empty($extranetSiteId)
				|| $currentUserIntranet
			)
			{
				$userSiteFields = CSocNetLogComponent::getSiteByDepartmentId($userFields["UF_DEPARTMENT"]);
				if (!empty($userSiteFields))
				{
					$siteId = $userSiteFields['LID'];
				}
			}
			elseif (
				!empty($extranetSiteId)
				&& !$currentUserIntranet
			)
			{
				$siteId = $extranetSiteId;
			}
			else
			{
				$siteId = CSite::getDefSite();
			}
		}

		$filter = [
			"EVENT_ID" => self::getBlogPostEventId(),
			"SITE_ID" => [ $siteId, false ],
			"<=LOG_DATE" => "NOW"
		];

		$dateWindowFilter = self::getDateWindowFilter($fields);
		$filter = array_merge($filter, $dateWindowFilter);

		if (
			isset($fields['POST_ID'])
			&& (int)$fields['POST_ID'] > 0
		)
		{
			$filter['SOURCE_ID'] = $fields['POST_ID'];
		}
		elseif (
			isset($fields['LOG_RIGHTS'])
			&& is_array($fields['LOG_RIGHTS'])
		)
		{
			$filter["LOG_RIGHTS"] = $fields['LOG_RIGHTS'];
		}

		$arListParams = array(
			"CHECK_RIGHTS" => "Y",
			"USE_FOLLOW" => "N",
			"USE_SUBSCRIBE" => "N"
		);

		$cursorMode = isset($fields['LAST_ID']) || isset($fields['FIRST_ID']);

		$selectionParams = self::getSelectionParams($fields, $n, $cursorMode);
		$arOrder = $selectionParams['order'];
		$navParams = $selectionParams['navParams'];
		$filter = array_merge($filter, $selectionParams['filter']);

		if ($cursorMode && $dateWindowFilter !== [] && ($navParams['nTopCount'] ?? 0) > 0)
		{
			$arListParams['REST_DATE_WINDOW'] = true;
		}

		$dbLog = CSocNetLog::GetList(
			$arOrder,
			$filter,
			false,
			$navParams,
			array("ID", "SOURCE_ID"),
			$arListParams
		);

		$arPostId = array();
		$lastLogId = 0;

		while ($arLog = $dbLog->Fetch())
		{
			$lastLogId = (int)$arLog["ID"];
			$arPostId[] = $arLog["SOURCE_ID"];
		}

		$cacheTtl = 2592000;
		$usePostCache = self::canCacheBlogPost();
		$postMap = [];
		$postCaches = [];
		$missIds = [];
		$culture = Bitrix\Main\Context::getCurrent()->getCulture();
		$fullDateFormat = $culture !== null ? $culture->getFormatDatetime() : CLang::GetDateFormat('FULL');
		$cacheContext = [self::getCurrentUserId(), LANGUAGE_ID, $fullDateFormat, CTimeZone::Enabled(), $tzOffset];
		$userFieldSchema = hash('sha256', serialize($USER_FIELD_MANAGER->GetUserFields('BLOG_POST', 0, LANGUAGE_ID)));

		try
		{
			foreach (array_unique($arPostId) as $postId)
			{
				$cacheId = 'blog_post_socnet_rest_orm_v2_'
					. hash('sha256', serialize([$postId, $cacheContext, $userFieldSchema]));
				$cacheDir = ComponentHelper::getBlogPostCacheDir([
					'TYPE' => 'post_general',
					'POST_ID' => $postId,
				]);
				if (!$usePostCache)
				{
					$missIds[] = $postId;

					continue;
				}
				$cache = self::createBlogPostCache();
				if ($cache->initCache($cacheTtl, $cacheId, $cacheDir))
				{
					$envelope = $cache->getVars();
					if (
						is_array($envelope)
						&& ($envelope['schema'] ?? null) === 3
						&& ($envelope['userFieldSchema'] ?? null) === $userFieldSchema
						&& is_array($envelope['post'] ?? null)
						&& is_array($envelope['guards'] ?? null)
						&& self::validateBlogPostGuards($envelope['guards'] ?? [], $cacheDir, $cacheTtl)
					)
					{
						$postMap[$postId] = $envelope['post'];

						continue;
					}
					$cache->clean($cacheId, $cacheDir);
				}
				$missIds[] = $postId;
				$guards = self::prepareBlogPostGuards((int)$postId, $cacheId, $cacheDir, $cacheTtl);
				if ($guards !== [])
				{
					$postCaches[$postId] = [$cache, $guards, $cacheDir];
				}
			}

			if ($missIds !== [])
			{
				$postFields = [
					'ID', 'BLOG_ID', 'PUBLISH_STATUS', 'TITLE', 'AUTHOR_ID', 'ENABLE_COMMENTS',
					'NUM_COMMENTS', 'CODE', 'MICRO', 'DETAIL_TEXT', 'DATE_PUBLISH', 'CATEGORY_ID',
					'HAS_SOCNET_ALL', 'HAS_TAGS', 'HAS_IMAGES', 'HAS_PROPS', 'HAS_COMMENT_IMAGES',
				];
				$projection = [];
				foreach ($postFields as $index => $field)
				{
					$projection['R' . $index] = $field === 'DATE_PUBLISH' ? 'REST_DATE_PUBLISH' : $field;
				}
				$dateExpression = str_replace('%', '%%', $DB->DateToCharFunction('REST_DATE_COLUMN', 'FULL'));
				$dateExpression = str_replace('REST_DATE_COLUMN', '%s', $dateExpression);
				$dbPost = PostTable::query()
					->registerRuntimeField(new ExpressionField('REST_DATE_PUBLISH', $dateExpression, ['DATE_PUBLISH']))
					->setSelect($projection)
					->whereIn('ID', $missIds)
					->where('PUBLISH_STATUS', BLOG_PUBLISH_STATUS_PUBLISH)
					->exec()
				;
				while ($row = $dbPost->fetchRaw())
				{
					$post = [];
					foreach ($postFields as $index => $field)
					{
						$post[$field] = $row['R' . $index];
					}
					$postId = (int)$post['ID'];
					if (!empty($post['DETAIL_TEXT']))
					{
						$post['DETAIL_TEXT'] = Emoji::decode($post['DETAIL_TEXT']);
					}
					if (!empty($post['DATE_PUBLISH']))
					{
						$post['DATE_PUBLISH'] = CRestUtil::convertDateTime($post['DATE_PUBLISH']);
					}
					if ($post['HAS_PROPS'] !== 'N')
					{
						$post = array_merge($post, $USER_FIELD_MANAGER->GetUserFields('BLOG_POST', $postId, LANGUAGE_ID));
					}

					if (!empty($post['UF_BLOG_POST_FILE']['VALUE']))
					{
						$post['FILES'] = $post['UF_BLOG_POST_FILE']['VALUE'];
					}

					$postMap[$postId] = $post;
					if (!isset($postCaches[$postId]))
					{
						continue;
					}
					[$cache, $guards, $cacheDir] = $postCaches[$postId];
					try
					{
						if (!$cache->startDataCache())
						{
							continue;
						}
						$cache->endDataCache([
							'schema' => 3,
							'userFieldSchema' => $userFieldSchema,
							'post' => $post,
							'guards' => $guards,
						]);
						if (self::validateBlogPostGuards($guards, $cacheDir, $cacheTtl))
						{
							unset($postCaches[$postId]);
						}
					}
					catch (Throwable $exception)
					{
						$cache->abortDataCache();

						throw $exception;
					}
				}
			}
		}
		finally
		{
			$cleanupException = null;
			foreach ($postCaches as [$cache, $guards, $cacheDir])
			{
				try
				{
					self::cleanBlogPostGuards($guards, $cacheDir);
				}
				catch (Throwable $exception)
				{
					$cleanupException ??= $exception;
				}
			}
			if ($cleanupException !== null)
			{
				throw $cleanupException;
			}
		}

		foreach ($postMap as $postId => &$post)
		{
			foreach ($post as $fieldName => &$userField)
			{
				if (str_starts_with($fieldName, 'UF_') && is_array($userField))
				{
					$userField['CUSTOM_DATA'] = $USER_FIELD_MANAGER->getCustomData($userField, (int)$postId);
				}
			}
			unset($userField);
			if (!empty($post['UF_BLOG_POST_FILE']['VALUE']))
			{
				$post['FILES'] = $post['UF_BLOG_POST_FILE']['VALUE'];
			}
		}
		unset($post);

		foreach ($arPostId as $key => $postId)
		{
			if (isset($postMap[$postId]))
			{
				$result[$key] = $postMap[$postId];
			}
		}

		ksort($result);

		if (!$cursorMode)
		{
			return self::setNavData($result, $dbLog);
		}

		$result = array_values($result);

		// an incremental walk has to be resumable after an incomplete page, so the end of the
		// selection is reported by the next empty page instead of a missing cursor.
		// The cursor comes from the last read log entry even when its post has been dropped.
		if ($lastLogId > 0)
		{
			$result['next'] = $lastLogId;
		}

		return $result;
	}

	private static function canCacheBlogPost(): bool
	{
		global $CACHE_MANAGER;

		$config = Bitrix\Main\Config\Configuration::getValue('cache');
		if (!empty($config['use_lock']) || !defined('BX_COMP_MANAGED_CACHE') || !$CACHE_MANAGER instanceof CCacheManager)
		{
			return false;
		}

		$engine = Cache::createCacheEngine(['actual_data' => true]);

		return in_array(get_class($engine), [
			Bitrix\Main\Data\CacheEngineFiles::class,
			Bitrix\Main\Data\CacheEngineRedis::class,
			Bitrix\Main\Data\CacheEngineMemcache::class,
			Bitrix\Main\Data\CacheEngineMemcached::class,
			Bitrix\Main\Data\CacheEngineApc::class,
			Bitrix\Main\Data\CacheEngineValKeyLight::class,
		], true);
	}

	private static function createBlogPostCache(): Cache
	{
		$cache = Cache::createInstance(['actual_data' => true]);
		$cache->noOutput();

		return $cache;
	}

	private static function prepareBlogPostGuards(int $postId, string $cacheId, string $cacheDir, int $ttl): array
	{
		global $CACHE_MANAGER;

		$taggedCache = new Bitrix\Main\Data\TaggedCache();
		$sweepTag = 'socnet_rest_orm_sweep_' . hash('sha256', serialize([$cacheId, $cacheDir]));
		$taggedCache->clearByTag($sweepTag);
		$nonce = bin2hex(random_bytes(16));
		$guards = [
			'nonce' => $nonce,
			'root' => 'blog_post_socnet_rest_guard_v1_' . $nonce,
			'child' => $cacheDir . '/rest_orm_guard/' . $nonce,
		];
		$marker = ['schema' => 1, 'nonce' => $nonce];
		$keepGuards = false;
		try
		{
			foreach ([$cacheDir, $guards['child']] as $directory)
			{
				$cache = self::createBlogPostCache();
				try
				{
					if (!$cache->startDataCache($ttl, $guards['root'], $directory))
					{
						return [];
					}
					$cache->endDataCache($marker);
				}
				catch (Throwable $exception)
				{
					$cache->abortDataCache();

					throw $exception;
				}
			}

			// Private tags must not propagate into the caller's global tag scopes.
			$taggedCache->startTagCache($guards['child']);
			try
			{
				$taggedCache->registerTag('socnet_rest_orm_guard_' . $nonce);
				$taggedCache->registerTag($sweepTag);
				$taggedCache->registerTag('blog_post_' . $postId);
				$taggedCache->endTagCache();
			}
			catch (Throwable $exception)
			{
				$taggedCache->abortTagCache();

				throw $exception;
			}

			// Preserve the native dependency in any caller-owned global tag scope.
			$CACHE_MANAGER->RegisterTag('blog_post_' . $postId);

			$keepGuards = self::validateBlogPostGuards($guards, $cacheDir, $ttl);

			return $keepGuards ? $guards : [];
		}
		finally
		{
			if (!$keepGuards)
			{
				self::cleanBlogPostGuards($guards, $cacheDir);
			}
		}
	}

	private static function cleanBlogPostGuards(array $guards, string $cacheDir): void
	{
		try
		{
			(new Bitrix\Main\Data\TaggedCache())->clearByTag('socnet_rest_orm_guard_' . $guards['nonce']);
		}
		finally
		{
			foreach ([$cacheDir, $guards['child']] as $directory)
			{
				self::createBlogPostCache()->clean($guards['root'], $directory);
			}
		}
	}

	private static function validateBlogPostGuards(array $guards, string $cacheDir, int $ttl): bool
	{
		$nonce = $guards['nonce'] ?? null;
		if (
			!is_string($nonce)
			|| preg_match('/^[a-f0-9]{32}$/D', $nonce) !== 1
			|| ($guards['root'] ?? null) !== 'blog_post_socnet_rest_guard_v1_' . $nonce
			|| ($guards['child'] ?? null) !== $cacheDir . '/rest_orm_guard/' . $nonce
		)
		{
			return false;
		}

		foreach ([$cacheDir, $guards['child']] as $directory)
		{
			$cache = self::createBlogPostCache();
			if (
				!$cache->initCache($ttl, $guards['root'], $directory)
				|| $cache->getVars() !== ['schema' => 1, 'nonce' => $nonce]
			)
			{
				return false;
			}
		}

		return true;
	}

	public static function getUserBlogPost($arParams, $offset, CRestServer $server): array
	{
		$arParams = array_change_key_case($arParams, CASE_UPPER);

		$result = Array(
			'POSTS' => array(),
			'FILES' => array(),
		);

		if (!Loader::includeModule("blog"))
		{
			return $result;
		}

		$userId = (int)(
			isset($arParams["USER_ID"])
			&& (int)$arParams["USER_ID"] > 0
			&& self::isAdmin()
				? $arParams["USER_ID"]
				: self::getCurrentUserId()
		);

		$otherUserMode = ($userId !== self::getCurrentUserId());

		if ($userId <= 0)
		{
			throw new RestException("User ID can't be empty", "ID_EMPTY", CRestServer::STATUS_WRONG_REQUEST);
		}

		if (isset($arParams['FIRST_ID']))
		{
			$options['FIRST_ID'] = (int)$arParams['FIRST_ID'];
		}
		else
		{
			$options['LAST_ID'] = isset($arParams['LAST_ID']) && (int)$arParams['LAST_ID'] > 0 ? (int)$arParams['LAST_ID'] : 0;
		}

		$options['LIMIT'] = isset($arParams['LIMIT'])? ((int)$arParams['LIMIT'] > 1000 ? 1000 : (int)$arParams['LIMIT']) : 100;

		$filter = [
			'=USER_ID' => $userId,
			'@EVENT_ID' => self::getBlogPostEventId()
		];

		if (isset($options['FIRST_ID']))
		{
			$order = [];

			if ((int)$options['FIRST_ID'] > 0)
			{
				$filter['>ID'] = $options['FIRST_ID'];
			}
		}
		else
		{
			$order = [ 'ID' => 'DESC' ];

			if (isset($options['LAST_ID']) && (int)$options['LAST_ID'] > 0)
			{
				$filter['<ID'] = (int)$options['LAST_ID'];
			}
		}

		$logIdList = array();

		$res = Bitrix\Socialnetwork\LogTable::getList(array(
			'filter' => $filter,
			'select' => array(
				'ID', 'SOURCE_ID'
			),
			'order' => $order,
			'limit' => $options['LIMIT']
		));

		$postIdList = array();
		while ($logFields = $res->fetch())
		{
			if ((int)$logFields['SOURCE_ID'] > 0)
			{
				$postIdList[] = $logFields['SOURCE_ID'];
				$logIdList[$logFields['SOURCE_ID']] = $logFields['ID'];
			}
		}

		$postIdList = array_unique($postIdList);
		if (empty($postIdList))
		{
			return $result;
		}

		$res = Bitrix\Blog\PostTable::getList([
			'filter' => [
				'@ID' => $postIdList,
			],
			'select' => [
				'ID', 'DATE_CREATE', 'TITLE', 'DETAIL_TEXT', 'UF_BLOG_POST_FILE'
			],
			'order' => [ 'ID' => 'DESC' ],
		]);

		$attachedIdList = [];
		$postAttachedList = [];

		while ($postFields = $res->fetch())
		{
			$result['POSTS'][$postFields['ID']] = [
				'ID' => (int)$logIdList[$postFields['ID']],
				'POST_ID' => (int)$postFields['ID'],
				'DATE_CREATE' => $postFields['DATE_CREATE'],
				'TITLE' => ($otherUserMode ? '' : (string)$postFields['TITLE']),
				'TEXT' => ($otherUserMode ? '' : (string)$postFields['DETAIL_TEXT']),
				'ATTACH' => [],
			];
			if (!empty($postFields['UF_BLOG_POST_FILE']))
			{
				if (is_array($postFields['UF_BLOG_POST_FILE']))
				{
					$attached = $postFields['UF_BLOG_POST_FILE'];
				}
				elseif ((int)$postFields['UF_BLOG_POST_FILE'] > 0)
				{
					$attached = array((int)$postFields['UF_BLOG_POST_FILE']);
				}
				else
				{
					$attached = array();
				}

				if (!empty($attached))
				{
					$attachedIdList = array_merge($attachedIdList, $attached);
				}

				$postAttachedList[$postFields['ID']] = $attached;
			}
		}

		$attachedObjectList = [];

		if (
			!empty($attachedIdList)
			&& Loader::includeModule('disk')
		)
		{
			$res = Bitrix\Disk\AttachedObject::getList([
				'filter' => [
					'@ID' => array_unique($attachedIdList)
				],
				'select' => [ 'ID', 'OBJECT_ID' ],
			]);
			while ($attachedObjectFields = $res->fetch())
			{
				$diskObjectId = $attachedObjectFields['OBJECT_ID'];

				if ($fileData = self::getFileData($diskObjectId))
				{
					$attachedObjectList[$attachedObjectFields['ID']] = $diskObjectId;
					$result['FILES'][$diskObjectId] = $fileData;
				}
			}
		}

		foreach ($result['POSTS'] as $key => $value)
		{
			if ($value['DATE_CREATE'] instanceof \Bitrix\Main\Type\DateTime)
			{
				$result['POSTS'][$key]['DATE_CREATE'] = date('c', $value['DATE_CREATE']->getTimestamp());
			}

			if (!empty($postAttachedList[$key]))
			{
				foreach ($postAttachedList[$key] as $attachedId)
				{
					if (!empty($attachedObjectList[$attachedId]))
					{
						$result['POSTS'][$key]['ATTACH'][] = $attachedObjectList[$attachedId];
					}
				}
			}

			$result['POSTS'][$key] = array_change_key_case($result['POSTS'][$key], CASE_LOWER);
		}

		$result['POSTS'] = array_values($result['POSTS']);
		$result['FILES'] = self::convertFileData($result['FILES']);

		return $result;
	}

	public static function addBlogPost($arFields)
	{
		global $APPLICATION;

		try
		{
			$post = Helper::addBlogPost($arFields, \Bitrix\Main\Engine\Controller::SCOPE_REST);
			$postId = is_array($post) && isset($post['id']) ? (int)$post['id'] : 0;
			if ($postId <= 0)
			{
				$e = $APPLICATION->getException();
				throw new RestException($e ? $e->getString() : 'Cannot add blog post');
			}
		}
		catch (Exception $e)
		{
			throw new RestException($e->getMessage(), $e->getCode());
		}

		return $postId;
	}

	public static function updateBlogPost($arFields)
	{
		global $APPLICATION;

		try
		{
			$post = Helper::updateBlogPost($arFields, \Bitrix\Main\Engine\Controller::SCOPE_REST);
			$postId = is_array($post) && isset($post['id']) ? (int)$post['id'] : 0;
			if ($postId <= 0)
			{
				$e = $APPLICATION->getException();
				throw new RestException($e ? $e->getString() : 'Cannot update blog post');
			}
		}
		catch (Exception $e)
		{
			throw new RestException($e->getMessage(), $e->getCode());
		}

		return $postId;
	}

	public static function deleteBlogPost($arFields): bool
	{
		try
		{
			$result = Helper::deleteBlogPost([
				'POST_ID' => (int) ($arFields['POST_ID'] ?? null),
			]);
		}
		catch (Exception $e)
		{
			throw new RestException($e->getMessage(), $e->getCode());
		}

		return $result;
	}

	public static function shareBlogPost($fields): bool
	{
		$postId = (int)$fields['POST_ID'];

		if ($postId <= 0)
		{
			throw new RestException('Wrong post ID');
		}

		if (!Loader::includeModule('blog'))
		{
			throw new RestException('Blog module not installed');
		}

		$siteId = (
			is_set($fields, "SITE_ID")
			&& !empty($fields["SITE_ID"])
				? $fields["SITE_ID"]
				: SITE_ID
		);

		$blogId = false;

		if (
			!is_set($fields, "BLOG_ID")
			|| (int)$fields["BLOG_ID"] <= 0
		)
		{
			$res = \Bitrix\Blog\PostTable::getList(array(
				'filter' => array(
					'=ID' => $postId
				),
				'select' => array('BLOG_ID')
			));
			if (
				($postFields = $res->fetch())
				&& !empty($postFields['BLOG_ID'])
			)
			{
				$blogId = (int)$postFields['BLOG_ID'];
			}
		}
		else
		{
			$blogId = (int)$fields["BLOG_ID"];
		}

		$blogPostPermsNewList = $fields['DEST'];

		if (!is_array($blogPostPermsNewList))
		{
			$blogPostPermsNewList = array($blogPostPermsNewList);
		}

		foreach ($blogPostPermsNewList as $key => $code)
		{
			if (
				$code !== 'UA'
				&& !preg_match('/^SG(\d+)$/', $code, $matches)
				&& !preg_match('/^U(\d+)$/', $code, $matches)
				&& !preg_match('/^UE(.+)$/', $code, $matches)
				&& !preg_match('/^DR(\d+)$/', $code, $matches)
			)
			{
				unset($blogPostPermsNewList[$key]);
			}
		}

		if (empty($blogPostPermsNewList))
		{
			throw new RestException('Wrong destinations');
		}

		$currentUserId = (
			isset($fields["USER_ID"])
			&& (int)$fields["USER_ID"] > 0
			&& self::isAdmin()
				? $fields["USER_ID"]
				: self::getCurrentUserId()
		);

		$currentUserPerm = self::getBlogPostPerm(array(
			'USER_ID' => $currentUserId,
			'POST_ID' => $postId
		));

		if ($currentUserPerm <= \Bitrix\Blog\Item\Permissions::READ)
		{
			throw new RestException('No read perms');
		}

		$resultFields = array(
			'ERROR_MESSAGE' => false,
			'PUBLISH_STATUS' => BLOG_PUBLISH_STATUS_PUBLISH
		);

		if (ModuleManager::isModuleInstalled('mail')
			&& ModuleManager::isModuleInstalled('intranet')
			&& (
				!Loader::includeModule('bitrix24')
				|| CBitrix24::isEmailConfirmed()
			)
		)
		{
			$destinationList = $blogPostPermsNewList;
			ComponentHelper::processBlogPostNewMailUserDestinations($destinationList);
			$blogPostPermsNewList = array_unique($destinationList);
		}

		$permsNew = ComponentHelper::checkBlogPostDestinationList(array(
			'DEST' => $blogPostPermsNewList,
			'SITE_ID' => $siteId,
			'AUTHOR_ID' => $currentUserId,
		), $resultFields);

		if ($resultFields['ERROR_MESSAGE'])
		{
			throw new RestException($resultFields['ERROR_MESSAGE']);
		}

		if ($resultFields['PUBLISH_STATUS'] !== BLOG_PUBLISH_STATUS_PUBLISH)
		{
			throw new RestException('No permissions to share by this user (ID =' . $currentUserId . ')');
		}

		$permsFull = array();
		$blogPostPermsOldList = CBlogPost::getSocNetPerms($postId);

		foreach ($blogPostPermsOldList as $type => $val)
		{
			foreach ($val as $id => $values)
			{
				if ($type !== 'U')
				{
					$permsFull[] = $type.$id;
				}
				else
				{
					$permsFull[] = (
						in_array('US' . $id, $values, true)
							? 'UA'
							: $type . $id
						);
				}
			}
		}

		foreach ($permsNew as $key => $code)
		{
			if (!in_array($code, $permsFull))
			{
				$permsFull[] = $code;
			}
			else
			{
				unset($permsNew[$key]);
			}
		}

		if (!empty($permsNew))
		{
			ComponentHelper::processBlogPostShare(
				array(
					"POST_ID" => $postId,
					"BLOG_ID" => $blogId,
					"SITE_ID" => $siteId,
					"SONET_RIGHTS" => $permsFull,
					"NEW_RIGHTS" => $permsNew,
					"USER_ID" => $currentUserId
				),
				array(
					'PATH_TO_POST' => \Bitrix\Socialnetwork\Helper\Path::get('userblogpost_page', $siteId)
				)
			);
		}

		return true;
	}

	public static function getBlogPostUsersImprtnt($fields): array
	{
		global $CACHE_MANAGER;

		if (!is_array($fields))
		{
			throw new RestException('Incorrect input data');
		}

		$arParams["postId"] = (int) ($fields['POST_ID'] ?? null);

		if ($arParams['postId'] <= 0)
		{
			throw new RestException('Wrong post ID');
		}

		$arParams["nTopCount"] = 500;
		$arParams["paramName"] = 'BLOG_POST_IMPRTNT';
		$arParams["paramValue"] = 'Y';

		$result = array();

		$cache = new CPHPCache();
		$cache_id = "blog_post_param_".serialize(array(
			$arParams["postId"],
			$arParams["nTopCount"],
			$arParams["paramName"],
			$arParams["paramValue"]
		));
		$cache_path = $CACHE_MANAGER->GetCompCachePath(CComponentEngine::MakeComponentPath("socialnetwork.blog.blog"))."/".$arParams["postId"];
		$cache_time = (defined("BX_COMP_MANAGED_CACHE") ? 3600*24*365 : 600);

		if ($cache->InitCache($cache_time, $cache_id, $cache_path))
		{
			$result = $cache->GetVars();
		}
		else
		{
			$cache->StartDataCache($cache_time, $cache_id, $cache_path);

			if (CModule::IncludeModule("blog"))
			{
				if (defined("BX_COMP_MANAGED_CACHE"))
				{
					$CACHE_MANAGER->StartTagCache($cache_path);
					$CACHE_MANAGER->RegisterTag($arParams["paramName"].$arParams["postId"]);
				}

				if ($arBlogPost = CBlogPost::GetByID($arParams["postId"]))
				{
					$postPerms = CBlogPost::GetSocNetPostPerms($arParams["postId"], true, self::getCurrentUserId(), $arBlogPost["AUTHOR_ID"]);
					if ($postPerms >= BLOG_PERMS_READ)
					{
						$res = CBlogUserOptions::GetList(
							[],
							[
								'POST_ID' => $arParams["postId"],
								'NAME' => $arParams["paramName"],
								'VALUE' => $arParams["paramValue"],
								'USER_ACTIVE' => 'Y',
							],
							[
								"nTopCount" => $arParams["nTopCount"],
								'SELECT' => [ 'USER_ID' ],
							]
						);
						if ($res)
						{
							while ($userOptionFields = $res->fetch())
							{
								$result[] = $userOptionFields['USER_ID'];
							}
						}
					}
				}

				if (defined("BX_COMP_MANAGED_CACHE"))
				{
					$CACHE_MANAGER->EndTagCache();
				}

				$cache->EndDataCache($result);
			}
		}

		return $result;
	}

	public static function getBlogComment($arParams): array
	{
		$result = [
			'COMMENTS' => [],
			'FILES' => [],
		];

		if (!Loader::includeModule('blog'))
		{
			return $result;
		}

		try
		{
			$commentReader = new BlogCommentReader();
			$commentList = $commentReader->read($arParams);
		}
		catch (ObjectNotFoundException $exception)
		{
			throw new RestException(
				$exception->getMessage(),
				RestException::ERROR_NOT_FOUND,
				CRestServer::STATUS_NOT_FOUND,
				$exception,
			);
		}
		catch (\InvalidArgumentException $exception)
		{
			throw new RestException(
				$exception->getMessage(),
				RestException::ERROR_ARGUMENT,
				CRestServer::STATUS_WRONG_REQUEST,
				$exception,
			);
		}

		$attachedIdList = [];
		$commentAttachedList = [];
		foreach ($commentList as $commentFields)
		{
			$commentId = (int)$commentFields['ID'];
			$result['COMMENTS'][$commentId] = [
				'ID' => $commentId,
				'COMMENT_ID' => $commentId,
				'POST_ID' => (int)$commentFields['POST_ID'],
				'PARENT_ID' => (int)$commentFields['PARENT_ID'],
				'AUTHOR_ID' => (int)$commentFields['AUTHOR_ID'],
				'DATE' => $commentFields['DATE_CREATE'],
				'TEXT' => (string)$commentFields['POST_TEXT'],
				'ATTACH' => [],
			];

			if ($commentAuxProvider = \Bitrix\Socialnetwork\CommentAux\Base::findProvider(
				$commentFields,
				[
					'mobile' => false,
					'bPublicPage' => true,
					'cache' => true,
				],
			))
			{
				$result['COMMENTS'][$commentId]['TEXT'] = $commentAuxProvider->getText();
			}

			$result['COMMENTS'][$commentId]['TEXT'] = Emoji::decode(
				$result['COMMENTS'][$commentId]['TEXT'],
			);

			$attached = $commentFields['UF_BLOG_COMMENT_FILE'] ?? [];
			if (!is_array($attached))
			{
				$attached = (int)$attached > 0 ? [(int)$attached] : [];
			}

			$attached = array_map('intval', $attached);
			if (!empty($attached))
			{
				$attachedIdList = array_merge($attachedIdList, $attached);
				$commentAttachedList[$commentId] = $attached;
			}
		}

		$attachedObjectList = [];
		if (!empty($attachedIdList) && Loader::includeModule('disk'))
		{
			$attachedFiles = $commentReader->readAttachedFiles($attachedIdList);
			$attachedObjectList = $attachedFiles['ATTACHED_OBJECTS'];
			foreach ($attachedFiles['FILES'] as $diskObjectId => $fileModel)
			{
				$result['FILES'][$diskObjectId] = self::getFileDataByModel($fileModel);
			}
		}

		foreach ($result['COMMENTS'] as $commentId => $comment)
		{
			if ($comment['DATE'] instanceof DateTime)
			{
				$result['COMMENTS'][$commentId]['DATE'] = date('c', $comment['DATE']->getTimestamp());
			}

			foreach ($commentAttachedList[$commentId] ?? [] as $attachedId)
			{
				if (isset($attachedObjectList[$attachedId]))
				{
					$result['COMMENTS'][$commentId]['ATTACH'][] = $attachedObjectList[$attachedId];
				}
			}

			$result['COMMENTS'][$commentId] = array_change_key_case(
				$result['COMMENTS'][$commentId],
				CASE_LOWER,
			);
		}

		$result['COMMENTS'] = array_values($result['COMMENTS']);
		$result['FILES'] = self::convertFileData($result['FILES']);

		return $result;
	}

	public static function getUserBlogComment($arParams, $offset, CRestServer $server): array
	{
		$arParams = array_change_key_case($arParams, CASE_UPPER);

		$result = Array(
			'COMMENTS' => array(),
			'FILES' => array(),
		);

		if (!Loader::includeModule("blog"))
		{
			return $result;
		}

		$userId = (int)(
			isset($arParams["USER_ID"])
			&& (int)$arParams['USER_ID'] > 0
			&& self::isAdmin()
				? $arParams["USER_ID"]
				: self::getCurrentUserId()
		);

		$otherUserMode = ($userId !== self::getCurrentUserId());

		if ($userId <= 0)
		{
			throw new RestException("User ID can't be empty", "ID_EMPTY", CRestServer::STATUS_WRONG_REQUEST);
		}

		if (isset($arParams['FIRST_ID']))
		{
			$options['FIRST_ID'] = (int)$arParams['FIRST_ID'];
		}
		else
		{
			$options['LAST_ID'] = (
				isset($arParams['LAST_ID']) && (int)$arParams['LAST_ID'] > 0
					? (int)$arParams['LAST_ID']
					: 0
			);
		}

		$options['LIMIT'] = (
			isset($arParams['LIMIT'])
				? (
					(int)$arParams['LIMIT'] > 1000
						? 1000
						: (int)$arParams['LIMIT'])
				: 100
		);

		$filter = [
			'=USER_ID' => $userId,
			'@EVENT_ID' => self::getBlogCommentEventId(),
		];

		if (isset($options['FIRST_ID']))
		{
			$order = array();

			if ((int)$options['FIRST_ID'] > 0)
			{
				$filter['>ID'] = $options['FIRST_ID'];
			}
		}
		else
		{
			$order = Array('ID' => 'DESC');

			if (isset($options['LAST_ID']) && (int)$options['LAST_ID'] > 0)
			{
				$filter['<ID'] = (int)$options['LAST_ID'];
			}
		}

		$logCommentIdList = array();

		$res = Bitrix\Socialnetwork\LogCommentTable::getList(array(
			'filter' => $filter,
			'select' => array(
				'ID', 'SOURCE_ID'
			),
			'order' => $order,
			'limit' => $options['LIMIT']
		));

		$commentIdList = [];
		while ($logCommentFields = $res->fetch())
		{
			if ((int)$logCommentFields['SOURCE_ID'] > 0)
			{
				$commentIdList[] = $logCommentFields['SOURCE_ID'];
				$logCommentIdList[$logCommentFields['SOURCE_ID']] = $logCommentFields['ID'];
			}
		}

		$commentIdList = array_unique($commentIdList);
		if (empty($commentIdList))
		{
			return $result;
		}

		$res = Bitrix\Blog\CommentTable::getList(array(
			'filter' => array(
				'@ID' => $commentIdList
			),
			'select' => array(
				'ID', 'AUTHOR_ID', 'POST_ID', 'DATE_CREATE', 'POST_TEXT', 'SHARE_DEST', 'UF_BLOG_COMMENT_FILE'
			),
			'order' => array('ID' => 'DESC')
		));

		$attachedIdList = array();
		$commentAttachedList = array();

		$loadedSocialnetwork = Loader::includeModule('socialnetwork');

		while ($commentFields = $res->fetch())
		{
			$result['COMMENTS'][$commentFields['ID']] = array(
				'ID' => (int)$logCommentIdList[$commentFields['ID']],
				'COMMENT_ID' => (int)$commentFields['ID'],
				'POST_ID' => (int)$commentFields['POST_ID'],
				'DATE' => $commentFields['DATE_CREATE'],
				'TEXT' => ($otherUserMode ? '' : (string)$commentFields['POST_TEXT']),
				'ATTACH' => array()
			);

			if (
				$loadedSocialnetwork
				&& ($commentAuxProvider = \Bitrix\Socialnetwork\CommentAux\Base::findProvider(
					$commentFields,
					array(
						"mobile" => false,
						"bPublicPage" => true,
						"cache" => true
					)
				)
			))
			{
				$result['COMMENTS'][$commentFields['ID']]['TEXT'] = $commentAuxProvider->getText();
			}

			if (!empty($commentFields['UF_BLOG_COMMENT_FILE']))
			{
				if (is_array($commentFields['UF_BLOG_COMMENT_FILE']))
				{
					$attached = $commentFields['UF_BLOG_COMMENT_FILE'];
				}
				elseif ((int)$commentFields['UF_BLOG_COMMENT_FILE'] > 0)
				{
					$attached = [ (int)$commentFields['UF_BLOG_COMMENT_FILE'] ];
				}
				else
				{
					$attached = [];
				}

				if (!empty($attached))
				{
					$attachedIdList = array_merge($attachedIdList, $attached);
				}

				$commentAttachedList[$commentFields['ID']] = $attached;
			}
		}

		$attachedObjectList = array();

		if (
			!empty($attachedIdList)
			&& Loader::includeModule('disk')
		)
		{
			$res = Bitrix\Disk\AttachedObject::getList(array(
				'filter' => array(
					'@ID' => array_unique($attachedIdList)
				),
				'select' => array('ID', 'OBJECT_ID')
			));
			while ($attachedObjectFields = $res->fetch())
			{
				$diskObjectId = $attachedObjectFields['OBJECT_ID'];
				if ($fileData = self::getFileData($diskObjectId))
				{
					$attachedObjectList[$attachedObjectFields['ID']] = $diskObjectId;
					$result['FILES'][$diskObjectId] = $fileData;
				}
			}
		}

		foreach ($result['COMMENTS'] as $key => $value)
		{
			if ($value['DATE'] instanceof \Bitrix\Main\Type\DateTime)
			{
				$result['COMMENTS'][$key]['DATE'] = date('c', $value['DATE']->getTimestamp());
			}

			if (!empty($commentAttachedList[$key]))
			{
				foreach ($commentAttachedList[$key] as $attachedId)
				{
					if (!empty($attachedObjectList[$attachedId]))
					{
						$result['COMMENTS'][$key]['ATTACH'][] = $attachedObjectList[$attachedId];
					}
				}
			}

			$result['COMMENTS'][$key] = array_change_key_case($result['COMMENTS'][$key], CASE_LOWER);
		}

		$result['COMMENTS'] = array_values($result['COMMENTS']);
		$result['FILES'] = self::convertFileData($result['FILES']);

		return $result;
	}

	public static function addBlogComment($fields): int
	{
		$authorId = (int)(
			isset($fields["USER_ID"])
			&& (int)$fields["USER_ID"] > 0
			&& self::isAdmin()
				? $fields["USER_ID"]
				: self::getCurrentUserId()
		);

		if (!Loader::includeModule('blog'))
		{
			throw new RestException('No blog module installed');
		}

		$postId = (int) ($fields['POST_ID'] ?? null);
		if ($postId <= 0)
		{
			throw new RestException('No post found');
		}

		$res = CBlogPost::getList(
			array(),
			array(
				"ID" => $postId
			),
			false,
			false,
			array("ID", "BLOG_ID", "AUTHOR_ID", "BLOG_OWNER_ID", "TITLE")
		);

		$post = $res->fetch();
		if (!$post)
		{
			throw new RestException('No post found');
		}

		$blog = CBlog::getById($post["BLOG_ID"]);
		if (!$blog)
		{
			throw new RestException('No blog found');
		}

		if (
			empty($fields["FILES"])
			&& !\Bitrix\Blog\Item\Comment::checkDuplicate(array(
				'MESSAGE' => $fields["TEXT"] ?? null,
				'BLOG_ID' => $post['BLOG_ID'],
				'POST_ID' => $post['ID'],
				'AUTHOR_ID' => $authorId,
		))
		)
		{
			throw new RestException('Duplicate comment');
		}

		$userIP = CBlogUser::getUserIP();

		$commentFields = array(
			"POST_ID" => $post['ID'],
			"BLOG_ID" => $post['BLOG_ID'],
			"TITLE" => '',
			"POST_TEXT" => $fields["TEXT"],
			"DATE_CREATE" => convertTimeStamp(time() + CTimeZone::getOffset(), "FULL"),
			"AUTHOR_IP" => $userIP[0],
			"AUTHOR_IP1" => $userIP[1],
			"URL" => $blog["URL"],
			"PARENT_ID" => false,
			"SEARCH_GROUP_ID" => $blog['GROUP_ID'],
			"AUTHOR_ID" => $authorId
		);

		$perm = \Bitrix\Blog\Item\Permissions::DENY;
		if ((int)$post['AUTHOR_ID'] === $authorId)
		{
			$perm = \Bitrix\Blog\Item\Permissions::FULL;
		}
		else
		{
			$postPerm = CBlogPost::getSocNetPostPerms($post["ID"]);
			if ($postPerm > \Bitrix\Blog\Item\Permissions::DENY)
			{
				$perm = CBlogComment::getSocNetUserPerms($post["ID"], $post["AUTHOR_ID"]);
			}
		}

		if ($perm === \Bitrix\Blog\Item\Permissions::DENY)
		{
			throw new RestException('No permissions');
		}

		if ($perm === \Bitrix\Blog\Item\Permissions::PREMODERATE)
		{
			$commentFields["PUBLISH_STATUS"] = BLOG_PUBLISH_STATUS_READY;
		}

		$result = CBlogComment::add($commentFields);
		if (!$result)
		{
			throw new RestException('Blog comment hasn\'t been added');
		}

		if (
			isset($fields["FILES"])
			&& Option::get('disk', 'successfully_converted', false)
			&& Loader::includeModule('disk')
			&& ($storage = \Bitrix\Disk\Driver::getInstance()->getStorageByUserId($authorId))
			&& ($folder = $storage->getFolderForUploadedFiles())
		)
		{
			// upload to storage
			$filesList = array();

			foreach ($fields["FILES"] as $tmp)
			{
				$fileFields = CRestUtil::saveFile($tmp);

				if (is_array($fileFields))
				{
					$file = $folder->uploadFile(
						$fileFields, // file array
						array(
							'NAME' => $fileFields["name"],
							'CREATED_BY' => $authorId
						),
						array(),
						true
					);

					if ($file)
					{
						$filesList[] = \Bitrix\Disk\Uf\FileUserType::NEW_FILE_PREFIX.$file->getId();
					}
				}
			}

			if (!empty($filesList)) // update post
			{
				CBlogComment::update(
					$result,
					array(
						"HAS_PROPS" => "Y",
						"UF_BLOG_COMMENT_FILE" => $filesList
					)
				);
			}
		}

		\Bitrix\Blog\Item\Comment::actionsAfter(array(
			'MESSAGE' => $commentFields["POST_TEXT"],
			'BLOG_ID' => $post["BLOG_ID"],
			'BLOG_OWNER_ID' => $post["BLOG_OWNER_ID"],
			'POST_ID' => $post["ID"],
			'POST_TITLE' => $post["TITLE"],
			'POST_AUTHOR_ID' => $post["AUTHOR_ID"],
			'COMMENT_ID' => $result,
			'AUTHOR_ID' => $authorId,
		));

		return $result;
	}

	public static function deleteBlogComment($fields): bool
	{
		$commentId = (int) ($fields['COMMENT_ID'] ?? null);

		if ($commentId <= 0)
		{
			throw new RestException('Wrong comment ID');
		}

		if (!Loader::includeModule('blog'))
		{
			throw new RestException('Blog module not installed');
		}

		$currentUserId = (
			isset($fields["USER_ID"])
			&& (int)$fields["USER_ID"] > 0
			&& self::isAdmin()
				? $fields["USER_ID"]
				: self::getCurrentUserId()
		);

		$currentUserPerm = self::getBlogCommentPerm(array(
			'USER_ID' => $currentUserId,
			'COMMENT_ID' => $commentId
		));

		if ($currentUserPerm < \Bitrix\Blog\Item\Permissions::FULL)
		{
			throw new RestException('No delete perms');
		}

		$commentFields = \Bitrix\Blog\Item\Comment::getById($commentId)->getFields();
		if (empty($commentId))
		{
			throw new RestException('No comment found');
		}

		if ($result = CBlogComment::Delete($commentId))
		{
			BXClearCache(true, ComponentHelper::getBlogPostCacheDir(array(
				'TYPE' => 'post_comments',
				'POST_ID' => $commentFields["POST_ID"]
			)));
			CBlogComment::DeleteLog($commentId);
		}

		return (bool)$result;
	}

	public static function getUserLogComment($arParams, $offset, CRestServer $server): array
	{
		$arParams = array_change_key_case($arParams, CASE_UPPER);

		$result = [
			'COMMENTS' => [],
			'FILES' => [],
		];

		$userId = (int)(
			isset($arParams["USER_ID"])
			&& (int)$arParams["USER_ID"] > 0
			&& self::isAdmin()
				? $arParams["USER_ID"]
				: self::getCurrentUserId()
		);

		$otherUserMode = ($userId !== self::getCurrentUserId());

		if ($userId <= 0)
		{
			throw new RestException("User ID can't be empty", "ID_EMPTY", CRestServer::STATUS_WRONG_REQUEST);
		}

		if (isset($arParams['FIRST_ID']))
		{
			$options['FIRST_ID'] = (int)$arParams['FIRST_ID'];
		}
		else
		{
			$options['LAST_ID'] = (
				isset($arParams['LAST_ID'])
				&& (int)$arParams['LAST_ID'] > 0
					? (int)$arParams['LAST_ID']
					: 0
			);
		}

		$options['LIMIT'] = (
			isset($arParams['LIMIT'])
				? (
					(int)$arParams['LIMIT'] > 1000
						? 1000
						: (int)$arParams['LIMIT'])
				: 100
		);

		$filter = array(
			'=USER_ID' => $userId,
			'@EVENT_ID' => self::getLogCommentEventId()
		);

		if (isset($options['FIRST_ID']))
		{
			$order = array();

			if ((int)$options['FIRST_ID'] > 0)
			{
				$filter['>ID'] = $options['FIRST_ID'];
			}
		}
		else
		{
			$order = [ 'ID' => 'DESC' ];

			if (isset($options['LAST_ID']) && (int)$options['LAST_ID'] > 0)
			{
				$filter['<ID'] = (int)$options['LAST_ID'];
			}
		}

		$res = Bitrix\Socialnetwork\LogCommentTable::getList(array(
			'filter' => $filter,
			'select' => array(
				'ID', 'LOG_ID', 'LOG_DATE', 'MESSAGE', 'UF_SONET_COM_DOC'
			),
			'order' => $order,
			'limit' => $options['LIMIT']
		));

		$attachedIdList = array();

		while ($commentFields = $res->fetch())
		{
			$result['COMMENTS'][$commentFields['ID']] = array(
				'ID' => (int)$commentFields['ID'],
				'COMMENT_ID' => (int)$commentFields['ID'],
				'LOG_ID' => (int)$commentFields['LOG_ID'],
				'DATE' => $commentFields['LOG_DATE'],
				'TEXT' => ($otherUserMode ? '' : (string)$commentFields['MESSAGE']),
				'ATTACH' => array()
			);

			if (!empty($commentFields['UF_SONET_COM_DOC']))
			{
				if (is_array($commentFields['UF_SONET_COM_DOC']))
				{
					$attached = $commentFields['UF_SONET_COM_DOC'];
				}
				elseif ((int)$commentFields['UF_SONET_COM_DOC'] > 0)
				{
					$attached = array((int)$commentFields['UF_SONET_COM_DOC']);
				}
				else
				{
					$attached = array();
				}

				if (!empty($attached))
				{
					$attachedIdList = array_merge($attachedIdList, $attached);
				}

				$commentAttachedList[$commentFields['ID']] = $attached;
			}
		}

		$attachedObjectList = array();

		if (
			!empty($attachedIdList)
			&& Loader::includeModule('disk')
		)
		{
			$res = Bitrix\Disk\AttachedObject::getList(array(
				'filter' => array(
					'@ID' => array_unique($attachedIdList)
				),
				'select' => array('ID', 'OBJECT_ID')
			));
			while ($attachedObjectFields = $res->fetch())
			{
				$diskObjectId = $attachedObjectFields['OBJECT_ID'];

				if ($fileData = self::getFileData($diskObjectId))
				{
					$attachedObjectList[$attachedObjectFields['ID']] = $diskObjectId;
					$result['FILES'][$diskObjectId] = $fileData;
				}
			}
		}

		foreach ($result['COMMENTS'] as $key => $value)
		{
			if ($value['DATE'] instanceof \Bitrix\Main\Type\DateTime)
			{
				$result['COMMENTS'][$key]['DATE'] = date('c', $value['DATE']->getTimestamp());
			}

			if (!empty($commentAttachedList[$key]))
			{
				foreach ($commentAttachedList[$key] as $attachedId)
				{
					if (!empty($attachedObjectList[$attachedId]))
					{
						$result['COMMENTS'][$key]['ATTACH'][] = $attachedObjectList[$attachedId];
					}
				}
			}

			$result['COMMENTS'][$key] = array_change_key_case($result['COMMENTS'][$key], CASE_LOWER);
		}

		$result['COMMENTS'] = array_values($result['COMMENTS']);
		$result['FILES'] = self::convertFileData($result['FILES']);

		return $result;
	}

	public static function deleteLogComment($arFields): bool
	{
		$commentId = (int)$arFields['COMMENT_ID'];

		if ($commentId <= 0)
		{
			throw new RestException('Wrong comment ID');
		}

		$currentUserId = (
			isset($arFields["USER_ID"])
			&& (int)$arFields["USER_ID"] > 0
			&& self::isAdmin()
				? $arFields["USER_ID"]
				: self::getCurrentUserId()
		);

		$commentFields = \Bitrix\Socialnetwork\Item\LogComment::getById($commentId)->getFields();
		if (empty($commentFields))
		{
			throw new RestException('No comment found');
		}

		$currentUserPerm = self::getLogCommentPerm(array(
			'USER_ID' => $currentUserId,
			'COMMENT_ID' => $commentId
		));

		if ($currentUserPerm < self::PERM_WRITE)
		{
			throw new RestException('No write perms');
		}

		$result = CSocNetLogComments::Delete($commentId);

		return (bool)$result;
	}

	private static function getBlogPostPerm($fields)
	{
		return Helper::getBlogPostPerm($fields);
	}

	private static function getBlogCommentPerm($fields)
	{
		if (!Loader::includeModule('blog'))
		{
			throw new RestException('Blog module not installed');
		}

		$result = Bitrix\Blog\Item\Permissions::DENY;

		$commentId = $fields['COMMENT_ID'];

		$currentUserId = (int)(
			isset($fields["USER_ID"])
			&& (int)$fields['USER_ID'] > 0
			&& self::isAdmin()
				? $fields["USER_ID"]
				: self::getCurrentUserId()
		);

		$arComment = self::getBlogCommentFields($commentId);
		if (empty($arComment))
		{
			return $result;
		}

		if ((int)$arComment["AUTHOR_ID"] === $currentUserId)
		{
			$result = Bitrix\Blog\Item\Permissions::FULL;
		}
		elseif (CSocNetUser::isUserModuleAdmin($currentUserId, SITE_ID))
		{
			$result = Bitrix\Blog\Item\Permissions::FULL;
		}
		elseif ($arComment['PUBLISH_STATUS'] === BLOG_PUBLISH_STATUS_PUBLISH)
		{
			$postItem = \Bitrix\Blog\Item\Post::getById($arComment['POST_ID']);
			$permsResult = $postItem->getSonetPerms(array(
				"CHECK_FULL_PERMS" => true
			));
			$result = $permsResult['PERM'];
			if (
				$result <= \Bitrix\Blog\Item\Permissions::READ
				&& $permsResult['READ_BY_OSG']
			)
			{
				$result = Bitrix\Blog\Item\Permissions::READ;
			}
			elseif ($result > \Bitrix\Blog\Item\Permissions::READ)
			{
				$result = \Bitrix\Blog\Item\Permissions::READ;
			}
		}

		return $result;
	}

	private static function getLogCommentPerm($arFields): string
	{
		$result = self::PERM_DENY;

		$commentId = $arFields['COMMENT_ID'];

		$currentUserId = (int)(
			isset($arFields["USER_ID"])
			&& (int)$arFields["USER_ID"] > 0
			&& self::isAdmin()
				? $arFields["USER_ID"]
				: self::getCurrentUserId()
		);

		if (
			CSocNetUser::isUserModuleAdmin($currentUserId, SITE_ID)
			|| (
				($arComment = self::getLogCommentFields($commentId))
				&& (int)$arComment['USER_ID'] === $currentUserId
			)
		)
		{
			$result = self::PERM_WRITE;
		}

		return $result;
	}

	private static function getBlogCommentFields($commentId): array
	{
		$result = array();
		if ($commentItem = \Bitrix\Blog\Item\Comment::getById($commentId))
		{
			$result = $commentItem->getFields();
		}
		return $result;
	}

	private static function getLogCommentFields($commentId): array
	{
		$result = array();
		if ($commentItem = \Bitrix\Socialnetwork\Item\LogComment::getById($commentId))
		{
			$result = $commentItem->getFields();
		}
		return $result;
	}

	private static function getFileData($diskObjectId)
	{
		$diskObjectId = (int)$diskObjectId;
		if ($diskObjectId <= 0)
		{
			return false;
		}

		if ($fileModel = \Bitrix\Disk\File::getById($diskObjectId))
		{
			return self::getFileDataByModel($fileModel);
		}

		return false;
	}

	private static function getFileDataByModel(\Bitrix\Disk\File $fileModel): array
	{
		$contentType = 'file';
		$imageParams = false;
		if (\Bitrix\Disk\TypeFile::isImage($fileModel))
		{
			$contentType = 'image';
			$params = $fileModel->getFile();
			$imageParams = Array(
				'width' => (int)$params['WIDTH'],
				'height' => (int)$params['HEIGHT'],
			);
		}
		else if (\Bitrix\Disk\TypeFile::isVideo($fileModel->getName()))
		{
			$contentType = 'video';
			$params = $fileModel->getView()->getPreviewData();
			$imageParams = Array(
				'width' => (int)$params['WIDTH'],
				'height' => (int)$params['HEIGHT'],
			);
		}

		$isImage = \Bitrix\Disk\TypeFile::isImage($fileModel);
		$urlManager = \Bitrix\Disk\Driver::getInstance()->getUrlManager();

		return array(
			'id' => (int)$fileModel->getId(),
			'date' => $fileModel->getCreateTime(),
			'type' => $contentType,
			'name' => $fileModel->getName(),
			'size' => (int)$fileModel->getSize(),
			'image' => $imageParams,
			'authorId' => (int)$fileModel->getCreatedBy(),
			'authorName' => CUser::FormatName(CSite::getNameFormat(false), $fileModel->getCreateUser(), true, true),
			'urlPreview' => (
				$fileModel->getPreviewId()
					? $urlManager->getUrlForShowPreview($fileModel, [ 'width' => 640, 'height' => 640])
					: (
						$isImage
							? $urlManager->getUrlForShowFile($fileModel, [ 'width' => 640, 'height' => 640])
							: null
					)
			),
			'urlShow' => ($isImage ? $urlManager->getUrlForShowFile($fileModel) : $urlManager->getUrlForDownloadFile($fileModel)),
			'urlDownload' => $urlManager->getUrlForDownloadFile($fileModel)
		);
	}

	private static function convertFileData($fileData): array
	{
		if (!is_array($fileData))
		{
			return array();
		}

		foreach ($fileData as $key => $value)
		{
			if ($value['date'] instanceof \Bitrix\Main\Type\DateTime)
			{
				$fileData[$key]['date'] = date('c', $value['date']->getTimestamp());
			}

			foreach (['urlPreview', 'urlShow', 'urlDownload'] as $field)
			{
				$url = $fileData[$key][$field];
				if (is_string($url) && $url && mb_strpos($url, 'http') !== 0)
				{
					$fileData[$key][$field] = self::getPublicDomain().$url;
				}
			}
		}

		return $fileData;
	}

	private static function getPublicDomain(): ?string
	{
		static $result = null;
		if ($result === null)
		{
			$result = (\Bitrix\Main\Context::getCurrent()->getRequest()->isHttps() ? "https" : "http")."://".((defined("SITE_SERVER_NAME") && SITE_SERVER_NAME <> '') ? SITE_SERVER_NAME : Option::get("main", "server_name", $_SERVER['SERVER_NAME']));
		}

		return $result;
	}

	public static function createGroup($fields)
	{
		if (!is_array($fields))
		{
			throw new RestException('Incorrect input data');
		}

		foreach ($fields as $key => $value)
		{
			if (in_array(mb_substr($key, 0, 1), [ '~', '=' ]))
			{
				unset($fields[$key]);
			}
		}

		if (isset($fields['IMAGE_FILE_ID']) && Loader::includeModule('disk'))
		{
			if (
				(($imageFileId = (int)$fields['IMAGE_FILE_ID']) > 0)
				&& ($file = File::loadById($imageFileId))
				&& $file->canRead($file->getStorage()->getSecurityContext(self::getCurrentUserId()))
			)
			{
				$image = \CFile::MakeFileArray($file->getFileId());
				$image['del'] = 'N';
				\CFile::ResizeImage($image, ['width' => 300, 'height' => 300]);
				$fields['IMAGE_ID'] = $image;

				unset($fields['IMAGE']);
			}
			else
			{
				unset($fields['IMAGE_FILE_ID']);
			}
		}

		if (isset($fields['IMAGE']))
		{
			$fields['IMAGE_ID'] = CRestUtil::saveFile($fields['IMAGE']);
			if (!$fields['IMAGE_ID'])
			{
				unset($fields['IMAGE_ID']);
			}
			unset($fields['IMAGE']);
		}

		$type = $fields['TYPE'] ?? null;

		if (Feature::isNewProjectsOn() && $type !== null)
		{
			if (!in_array($type, [Type::Collab->value, Type::Scrum->value], true))
			{
				throw new RestException('Field \'TYPE\' can only be set for a \'collab\' or a \'scrum\'');
			}

			if (
				$type === Type::Collab->value
				&& ($fields['PROJECT'] ?? null) !== 'Y'
			)
			{
				throw new RestException('Field \'PROJECT\' must be set to \'Y\' for a collab');
			}
		}

		$validateExtranetField = static fn ($siteId) =>
			Option::get('socialnetwork', 'enable_extranet_for_groups', 0)
			|| (
				Loader::includeModule('extranet')
				&& !CExtranet::IsExtranetSite($siteId)
			)
		;

		if (!isset($fields['SITE_ID']))
		{
			$fields['SITE_ID'] = [SITE_ID];
		}
		else
		{
			$siteIds = is_array($fields['SITE_ID']) ? $fields['SITE_ID'] : [$fields['SITE_ID']];
			$filteredSiteIds = array_filter($siteIds, $validateExtranetField);

			if (empty($filteredSiteIds))
			{
				$fields['SITE_ID'] = [SITE_ID];
			}
			else
			{
				$fields['SITE_ID'] = $filteredSiteIds;
			}
		}

		$siteIdForCheck = $fields['SITE_ID'][0];

		if (
			Loader::includeModule('extranet')
			&& !CExtranet::isIntranetUser()
		)
		{
			$siteIdForCheck = self::getExtranetSiteId();
			$fields['SITE_ID'][] = $siteIdForCheck;
			$fields['VISIBLE'] = 'N';
			$fields['OPENED'] = 'N';
		}

		if (!\Bitrix\Socialnetwork\Helper\Workgroup::canCreate([
			'siteId' => $siteIdForCheck,
			'checkAdminSession' => false,
		]))
		{
			throw new RestException('You have no permissions to create a group');
		}

		if (
			!is_set($fields, "SUBJECT_ID")
			|| (int)$fields["SUBJECT_ID"] <= 0
		)
		{
			$rsSubject = CSocNetGroupSubject::GetList(
				array("SORT" => "ASC"),
				array("SITE_ID" => $fields["SITE_ID"]),
				false,
				false,
				array("ID")
			);
			if ($arSubject = $rsSubject->Fetch())
			{
				$fields["SUBJECT_ID"] = $arSubject["ID"];
			}
		}

		$initiatePerms = [
			UserToGroupTable::ROLE_OWNER,
			UserToGroupTable::ROLE_MODERATOR,
			UserToGroupTable::ROLE_USER,
		];
		if (
			!isset($fields['INITIATE_PERMS'])
			|| !in_array($fields['INITIATE_PERMS'], $initiatePerms, true)
		)
		{
			$isExtranetInstalled =  (
				ModuleManager::isModuleInstalled('intranet')
				&& ModuleManager::isModuleInstalled('extranet')
				&& !empty(Option::get('extranet', 'extranet_site'))
			);
			$isExtranet = (
				$isExtranetInstalled
				&& Loader::includeModule('extranet')
				&& \CExtranet::IsExtranetSite()
			);

			$fields['INITIATE_PERMS'] = ($isExtranet ? UserToGroupTable::ROLE_MODERATOR : UserToGroupTable::ROLE_USER);
		}

		if (!empty($fields['PROJECT_DATE_START']))
		{
			$fields['PROJECT_DATE_START'] = CRestUtil::unConvertDate($fields['PROJECT_DATE_START']);
		}
		if (!empty($fields['PROJECT_DATE_FINISH']))
		{
			$fields['PROJECT_DATE_FINISH'] = CRestUtil::unConvertDate($fields['PROJECT_DATE_FINISH']);
		}

		$ownerId = (
			!empty($fields['OWNER_ID'])
			&& (int)$fields['OWNER_ID'] > 0
			&& self::isCurrentUserAdmin()
				? (int)$fields['OWNER_ID']
				: self::getCurrentUserId()
		);

		Workgroup::mutateScrumFormFields($fields);

		if (Feature::isNewProjectsOn())
		{
			$projectDateStart = !empty($fields['PROJECT_DATE_START'])
				? DateTime::createFromText($fields['PROJECT_DATE_START'])
				: null;
			$projectDateFinish = !empty($fields['PROJECT_DATE_FINISH'])
				? DateTime::createFromText($fields['PROJECT_DATE_FINISH'])
				: null;

			$projectDates = null;
			if ($projectDateStart !== null || $projectDateFinish !== null)
			{
				$projectDates = (new ProjectDates(
					start: $projectDateStart,
					finish: $projectDateFinish,
				))->toArray();
			}

			$project = Project::mapFromArray([
				'name' => $fields['NAME'] ?? null,
				'description' => $fields['DESCRIPTION'] ?? null,
				'goal' => $fields['GOAL'] ?? null,
				'ownerId' => $ownerId,
				'privacyType' => PrivacyType::fromLegacyFlags(
					visible: $fields['VISIBLE'] ?? null,
					opened: $fields['OPENED'] ?? null,
				)->value,
				'dates' => $projectDates,
			]);

			$result = (new AddProjectCommand(
				input: $project,
				userId: self::getCurrentUserId(),
				isCurrentUserModuleAdmin: \CSocNetUser::isCurrentUserModuleAdmin(),
			))->run();

			if (!$result->isSuccess())
			{
				throw new RestException($result->getError()?->getMessage());
			}

			$groupId = (int)($result->getData()['projectId'] ?? null);
		}
		else
		{
			$groupId = CSocNetGroup::createGroup($ownerId, $fields, false);
		}

		if ($groupId <= 0)
		{
			throw new RestException('Cannot create group');
		}

		CSocNetFeatures::SetFeature(
			SONET_ENTITY_GROUP,
			$groupId,
			'files',
			true
		);

		if (
			isset($fields['GROUP_THEME_ID'])
			&& Loader::includeModule('intranet')
		)
		{
			$siteTemplateId = 'bitrix24';

			if ($themePicker = new ThemePicker($siteTemplateId, SITE_ID, self::getCurrentUserId(), ThemePicker::ENTITY_TYPE_SONET_GROUP, $groupId))
			{
				if (empty($fields['GROUP_THEME_ID']))
				{
					$themesList = $themePicker->getPatternThemes();
					$themePickerData = $themesList[array_rand($themesList)];
					$fields['GROUP_THEME_ID'] = $themePickerData['id'];
				}

				try
				{
					$themePicker->setCurrentThemeId($fields['GROUP_THEME_ID']);
					unset($themePicker);
				}
				catch (ArgumentException $exception)
				{

				}
			}
		}

		return $groupId;
	}

	public static function updateGroup($arFields)
	{
		foreach ($arFields as $key => $value)
		{
			if (in_array(mb_substr($key, 0, 1), [ '~', '=' ]))
			{
				unset($arFields[$key]);
			}
		}

		if (isset($arFields['IMAGE_FILE_ID']) && Loader::includeModule('disk'))
		{
			$imageFileId = (int)$arFields['IMAGE_FILE_ID'];

			if ($imageFileId === 0)
			{
				$arFields['IMAGE_ID'] = ['del' => 'Y'];
				unset($arFields['IMAGE']);
			}
			else if (
				$imageFileId > 0
				&& ($file = File::loadById($imageFileId))
				&& $file->canRead($file->getStorage()->getSecurityContext(self::getCurrentUserId()))
			)
			{
				$image = \CFile::MakeFileArray($file->getFileId());
				$image['del'] = 'N';
				\CFile::ResizeImage($image, ['width' => 300, 'height' => 300]);
				$arFields['IMAGE_ID'] = $image;

				unset($arFields['IMAGE']);
			}
			else
			{
				unset($arFields['IMAGE_FILE_ID']);
			}
		}

		if (isset($arFields['IMAGE']))
		{
			$arFields['IMAGE_ID'] = CRestUtil::saveFile($arFields['IMAGE']);
			if (!$arFields['IMAGE_ID'])
			{
				$arFields['IMAGE_ID'] = array('del' => 'Y');
			}
			unset($arFields['IMAGE']);
		}

		if (!empty($arFields['PROJECT_DATE_START']))
		{
			$arFields['PROJECT_DATE_START'] = CRestUtil::unConvertDate($arFields['PROJECT_DATE_START']);
		}
		if (!empty($arFields['PROJECT_DATE_FINISH']))
		{
			$arFields['PROJECT_DATE_FINISH'] = CRestUtil::unConvertDate($arFields['PROJECT_DATE_FINISH']);
		}

		$groupID = $arFields['GROUP_ID'] ?? null;
		unset($arFields['GROUP_ID']);

		if ((int)$groupID <= 0)
		{
			throw new RestException('Wrong group ID');
		}

		$isModifySiteIdsNeeded =
			isset($arFields['SITE_ID'])
			&& !Option::get('socialnetwork', 'enable_extranet_for_groups', 0)
		;

		if ($isModifySiteIdsNeeded)
		{
			$arFields['SITE_ID'] = self::getModifiedGroupSiteIdsForDisabledExtranet(
				$groupID,
				is_array($arFields['SITE_ID']) ? $arFields['SITE_ID'] : [$arFields['SITE_ID']]
			);
		}

		if (!Workgroup\Access::canUpdate([
			'groupId' => $groupID,
			'checkAdminSession' => false,
		]))
		{
			throw new RestException('User has no permissions to update group');
		}

		$groupFields = \Bitrix\Socialnetwork\WorkgroupTable::getList([
			'select' => [
				'TYPE',
				'PROJECT',
				'SITE_ID',
				'OWNER_ID',
				'NAME',
			],
			'filter' => ['ID' => $groupID],
		])->fetch();

		$currentType = $groupFields['TYPE'] ?? null;
		$newType = $arFields['TYPE'] ?? null;
		$currentProjectValue = $groupFields['PROJECT'] ?? null;
		$newProjectValue = isset($arFields['PROJECT']) ? (string)$arFields['PROJECT'] : $currentProjectValue;

		if (Feature::isNewProjectsOn())
		{
			if (
				$newType !== null
				&& !in_array($newType, [Type::Scrum->value, Type::Collab->value], true)
			)
			{
				throw new RestException('Field \'TYPE\' can be updated only for scrum or collab');
			}

			$isCollab = ($currentType === Type::Collab->value);
			if ($isCollab)
			{
				if ($newType !== null && $newType !== $currentType)
				{
					throw new RestException('Field \'TYPE\' can not be updated for collab');
				}

				if (
					$currentProjectValue === 'Y'
					&& $newProjectValue !== 'Y'
				)
				{
					throw new RestException('Field \'PROJECT\' can not be updated from \'Y\' for collab');
				}
			}

			$isScrum = ($currentType === Type::Scrum->value);
			if ($isScrum && $newType === Type::Collab->value)
			{
				throw new RestException(
					'Field \'TYPE\' can not be updated from scrum to collab. Use \\Bitrix\\Socialnetwork\\V2\\Internal\\Service\\Convert\\ConvertService for conversion'
				);
			}
		}

		$preflight = ExternalMembershipValidator::validateFields((int)$groupID, $arFields);
		if (!$preflight->isSuccess())
		{
			throw new RestException(implode('; ', $preflight->getErrorMessages()));
		}

		$res = CSocNetGroup::Update($groupID, $arFields, false);
		if ((int)$res <= 0)
		{
			throw new RestException('Cannot update group');
		}

		$newOwnerId = (int)($arFields['OWNER_ID'] ?? 0);
		if ($newOwnerId && $newOwnerId !== (int)$groupFields['OWNER_ID'])
		{
			CSocNetUserToGroup::setOwner($newOwnerId, $groupID, $groupFields);
		}

		return $res;
	}

	private static function getModifiedGroupSiteIdsForDisabledExtranet(int $groupId, array $siteIds): array
	{
		if (!Loader::includeModule('extranet'))
		{
			return $siteIds;
		}

		$leaveGroupTypeExtranet = CExtranet::IsExtranetSocNetGroup($groupId);

		$extranetSiteId = CExtranet::GetExtranetSiteID();

		$addSiteIdIfMissing = static function (array &$siteIds, mixed $siteId) {
			if (!in_array($siteId, $siteIds, true))
			{
				$siteIds[] = $siteId;
			}
		};

		$removeSiteIdIfExists = static function (array &$siteIds, mixed $siteId) {
			$key = array_search($siteId, $siteIds, true);

			if ($key !== false)
			{
				unset($siteIds[$key]);
			}
		};

		$addSiteIdIfMissing(
			$siteIds,
			$leaveGroupTypeExtranet ? $extranetSiteId : SITE_ID
		);
		$removeSiteIdIfExists(
			$siteIds,
			$leaveGroupTypeExtranet ? SITE_ID : $extranetSiteId
		);

		return $siteIds;
	}

	public static function deleteGroup($arFields): bool
	{
		$groupId = (int) ($arFields['GROUP_ID'] ?? null);

		if ($groupId <= 0)
		{
			throw new RestException('Wrong group ID');
		}

		$filter = [
			'ID' => $groupId,
		];

		if (!self::isCurrentUserAdmin())
		{
			$filter['CHECK_PERMISSIONS'] = self::getCurrentUserId();
		}

		$res = CSocNetGroup::GetList([], $filter);
		$groupFields = $res->Fetch();
		if (!is_array($groupFields))
		{
			throw new RestException('Socialnetwork group not found');
		}

		if (
			(int)$groupFields["OWNER_ID"] !== self::getCurrentUserId()
			&& !self::isCurrentUserAdmin()
		)
		{
			throw new RestException('User has no permissions to delete group');
		}

		if (!CSocNetGroup::Delete($groupFields["ID"]))
		{
			throw new RestException('Cannot delete group');
		}

		return true;
	}

	public static function setGroupOwner($arFields): bool
	{
		try
		{
			return Workgroup::setOwner([
				'groupId' => $arFields['GROUP_ID'] ?? null,
				'userId' => $arFields['USER_ID'] ?? null,
			]);
		}
		catch(Exception $e)
		{
			throw new RestException($e->getMessage(), $e->getCode());
		}
	}

	public static function getGroup($arFields, $n, $server)
	{
		$arOrder = $arFields['ORDER'] ?? null;
		if (!is_array($arOrder))
		{
			$arOrder = array("ID" => "DESC");
		}

		if (
			($arFields['IS_ADMIN'] ?? null) === 'Y'
			&& !self::isCurrentUserAdmin()
		)
		{
			unset($arFields['IS_ADMIN']);
		}

		$filter = self::checkGroupFilter($arFields['FILTER'] ?? null);

		if (
			isset($arFields['GROUP_ID'])
			&& (int)$arFields['GROUP_ID'] > 0
		)
		{
			$filter['ID'] = $arFields['GROUP_ID'];
		}

		if (($arFields['IS_ADMIN'] ?? null) !== 'Y')
		{
			$filter['CHECK_PERMISSIONS'] = self::getCurrentUserId();
		}

		$extranetSiteId = self::getExtranetSiteId();

		if (
			$extranetSiteId
			&& ($arFields['IS_ADMIN'] ?? null) !== 'Y'
			&& self::getCurrentUserType() === 'extranet'
		)
		{
			$filter['SITE_ID'] = $extranetSiteId;
		}

		$result = [];
		$res = CSocNetGroup::GetList($arOrder, $filter, false, self::getNavData($n));
		while ($groupFields = $res->Fetch())
		{
			if (!empty($groupFields['NAME']))
			{
				$groupFields['NAME'] = Emoji::decode($groupFields['NAME']);
			}
			if (!empty($groupFields['DESCRIPTION']))
			{
				$groupFields['DESCRIPTION'] = Emoji::decode($groupFields['DESCRIPTION']);
			}

			$groupFields['DATE_CREATE'] = CRestUtil::ConvertDateTime($groupFields['DATE_CREATE']);
			$groupFields['DATE_UPDATE'] = CRestUtil::ConvertDateTime($groupFields['DATE_UPDATE']);
			$groupFields['DATE_ACTIVITY'] = CRestUtil::ConvertDateTime($groupFields['DATE_ACTIVITY']);

			if ($groupFields['IMAGE_ID'] > 0)
			{
				$groupFields['IMAGE'] = self::getFile($groupFields['IMAGE_ID']);
			}

			if ($extranetSiteId)
			{
				$groupFields["IS_EXTRANET"] = "N";
				$rsGroupSite = CSocNetGroup::GetSite($groupFields["ID"]);
				while ($arGroupSite = $rsGroupSite->Fetch())
				{
					if ($arGroupSite["LID"] === $extranetSiteId)
					{
						$groupFields["IS_EXTRANET"] = "Y";
						break;
					}
				}
			}

			unset($groupFields['INITIATE_PERMS'], $groupFields['SPAM_PERMS'], $groupFields['IMAGE_ID']);

			$result[] = $groupFields;
		}

		return self::setNavData($result, $res);
	}

	public static function getGroupUsers($arFields, $n, $server): array
	{
		$GROUP_ID = (int) ($arFields['ID'] ?? null);

		if ($GROUP_ID <= 0)
		{
			throw new RestException('Wrong socialnetwork group ID');
		}

		$filter = [
			'ID' => $GROUP_ID,
		];

		if (!self::isCurrentUserAdmin())
		{
			$filter['CHECK_PERMISSIONS'] = self::getCurrentUserId();

			if (self::getCurrentUserType() === 'extranet')
			{
				$filter['SITE_ID'] = self::getExtranetSiteId();
			}
		}

		$res = CSocNetGroup::GetList([], $filter);
		$groupFields = $res->fetch();
		if (!is_array($groupFields))
		{
			throw new RestException('Socialnetwork group not found');
		}

		$res = CSocNetUserToGroup::getList(
			[ 'ID' => 'ASC' ],
			array(
				'GROUP_ID' => $groupFields['ID'],
				'<=ROLE' => SONET_ROLES_USER,
				'=USER_ACTIVE' => 'Y'
			),
			false,
			false,
			[ 'USER_ID', 'ROLE' ]
		);

		$result = [];
		while ($relationFields = $res->fetch())
		{
			$result[] = $relationFields;
		}

		return $result;
	}

	public static function inviteGroupUsers($arFields): array
	{
		$groupID = $arFields['GROUP_ID'] ?? null;
		$arUserID = $arFields['USER_ID'] ?? null;
		$message = $arFields['MESSAGE'] ?? null;

		if ((int)$groupID <= 0)
		{
			throw new RestException('Wrong group ID');
		}

		if (
			(!is_array($arUserID) && (int)$arUserID <= 0)
			|| (is_array($arUserID) && count($arUserID) <= 0)
		)
		{
			throw new RestException('Wrong user IDs');
		}

		if (!is_array($arUserID))
		{
			$arUserID = array($arUserID);
		}

		$arSuccessID = array();

		$dbRes = CSocNetGroup::GetList(array(), array(
			"ID" => $groupID,
			"CHECK_PERMISSIONS" => self::getCurrentUserId(),
		));
		$arGroup = $dbRes->Fetch();
		if (!is_array($arGroup))
		{
			throw new RestException('Socialnetwork group not found');
		}

		$preflight = ExternalMembershipValidator::validateUsers((int)$groupID, $arUserID, UserToGroupTable::ROLE_USER);
		if (!$preflight->isSuccess())
		{
			throw new RestException(implode('; ', $preflight->getErrorMessages()));
		}

		foreach ($arUserID as $user_id)
		{
			$isCurrentUserTmp = (self::getCurrentUserId() === (int)$user_id);
			$canInviteGroup = CSocNetUserPerms::CanPerformOperation(self::getCurrentUserId(), $user_id, "invitegroup", self::isCurrentUserAdmin());
			$user2groupRelation = CSocNetUserToGroup::GetUserRole($user_id, $arGroup["ID"]);

			if (
				!$isCurrentUserTmp && $canInviteGroup && !$user2groupRelation
				&& CSocNetUserToGroup::SendRequestToJoinGroup(self::getCurrentUserId(), $user_id, $arGroup["ID"], $message, true)
			)
			{
				$arSuccessID[] = $user_id;
			}
		}

		return $arSuccessID;
	}

	public static function requestGroupUser($arFields): bool
	{
		$groupID = $arFields['GROUP_ID'] ?? null;
		$message = $arFields['MESSAGE'] ?? null;

		if ((int)$groupID <= 0)
		{
			throw new RestException('Wrong group ID');
		}

		$filter = [
			'ID' => $groupID,
			'CHECK_PERMISSIONS' => self::getCurrentUserId(),
		];
		if (self::getCurrentUserType() === 'extranet')
		{
			$filter['SITE_ID'] = self::getExtranetSiteId();
		}
		$dbRes = CSocNetGroup::getList([], $filter);
		$arGroup = $dbRes->Fetch();
		if (is_array($arGroup))
		{
			$url = (CMain::IsHTTPS() ? "https://" : "http://").$_SERVER["HTTP_HOST"].CComponentEngine::MakePathFromTemplate("/workgroups/group/#group_id#/requests/", array("group_id" => $arGroup["ID"]));

			if (!CSocNetUserToGroup::SendRequestToBeMember(self::getCurrentUserId(), $arGroup["ID"], $message, $url, false))
			{
				throw new RestException('Cannot request to join group');
			}

			return true;
		}

		throw new RestException('Socialnetwork group not found');
	}

	public static function addGroupUsers($arFields): array
	{
		$groupId = $arFields['GROUP_ID'] ?? null;
		$userIdList = $arFields['USER_ID'] ?? null;

		if ((int)$groupId <= 0)
		{
			throw new RestException('Wrong group ID');
		}

		if (!self::isCurrentUserAdmin())
		{
			throw new RestException('No permissions to add users');
		}

		if (
			(!is_array($userIdList) && (int)$userIdList <= 0)
			|| (is_array($userIdList) && count($userIdList) <= 0)
		)
		{
			throw new RestException('Wrong user IDs');
		}

		if (!is_array($userIdList))
		{
			$userIdList = [ $userIdList ];
		}

		$res = CSocNetGroup::getList([], ['ID' => $groupId], false, false, ['ID', 'OWNER_ID', 'TYPE']);
		$groupFields = $res->fetch();
		if (!is_array($groupFields))
		{
			throw new RestException('Socialnetwork group not found');
		}

		$useMembershipPolicy = !Loader::includeModule('extranet') && $groupFields['TYPE'] === Type::Collab->value;
		if ($useMembershipPolicy)
		{
			$userIdList = array_values(array_filter(array_unique(array_map('intval', $userIdList)),
				static fn(int $id): bool => $id > 0,
			));
			$existingUserIds = [];
			foreach (array_chunk($userIdList, 500) as $batch)
			{
				$users = \Bitrix\Main\UserTable::getList([
					'select' => ['ID'],
					'filter' => ['@ID' => $batch],
				]);
				while ($user = $users->fetch())
				{
					$existingUserIds[] = (int)$user['ID'];
				}
			}
			$userIdList = array_values(array_intersect($userIdList, $existingUserIds));
			if ($userIdList === [])
			{
				return [];
			}
			$relations = UserToGroupTable::getList([
				'select' => ['USER_ID'],
				'filter' => ['=GROUP_ID' => $groupId, '@USER_ID' => $userIdList],
			]);
			$relatedUserIds = [];
			while ($relation = $relations->fetch())
			{
				$relatedUserIds[] = (int)$relation['USER_ID'];
			}
			$userIdList = array_values(array_diff($userIdList, $relatedUserIds));
			if ($userIdList === [])
			{
				return [];
			}

			$preflight = ExternalMembershipValidator::validateUsers((int)$groupId, $userIdList, UserToGroupTable::ROLE_USER);
			if (!$preflight->isSuccess())
			{
				throw new RestException(implode('; ', $preflight->getErrorMessages()));
			}
		}

		if (
			!empty($userIdList)
			&& !$useMembershipPolicy
			&& Loader::includeModule('intranet')
		)
		{
			$extranetSiteId = self::getExtranetSiteId();

			$res = \Bitrix\Intranet\UserTable::getList([
				'filter' => [
					'@ID' => $userIdList
				],
				'select' => [ 'ID', 'USER_TYPE' ]
			]);
			$userIdList = [];
			while ($userFields = $res->fetch())
			{
				if (!in_array($userFields['USER_TYPE'], [ 'employee', 'extranet' ]))
				{
					continue;
				}
				$userIdList[] = $userFields['ID'];

				if (
					$userFields['USER_TYPE'] === 'extranet'
					&& $extranetSiteId
				)
				{
					$groupSiteList = [];
					$resSite = \Bitrix\Socialnetwork\WorkgroupSiteTable::getList([
						'filter' => [
							'=GROUP_ID' => $groupId
						],
						'select' => [ 'SITE_ID' ]
					]);
					while ($groupSite = $resSite->fetch())
					{
						$groupSiteList[] = $groupSite['SITE_ID'];
					}
					if (!in_array($extranetSiteId, $groupSiteList, true))
					{
						$groupSiteList[] = $extranetSiteId;
						CSocNetGroup::update($groupId, [
							'SITE_ID' => $groupSiteList
						]);
					}
				}
			}
		}

		$validationContext = $useMembershipPolicy ? ExternalMembershipValidationContext::create(
			(int)$groupId, $userIdList, UserToGroupTable::ROLE_USER,
		) : null;
		$successUserId = [];

		foreach ($userIdList as $userId)
		{
			$user2groupRelation = CSocNetUserToGroup::getUserRole($userId, $groupId);
			if ($user2groupRelation)
			{
				continue;
			}

			if (CSocNetUserToGroup::add([
				"USER_ID" => $userId,
				"GROUP_ID" => $groupId,
				"ROLE" => UserToGroupTable::ROLE_USER,
				"=DATE_CREATE" => CDatabase::currentTimeFunction(),
				"=DATE_UPDATE" => CDatabase::currentTimeFunction(),
				"MESSAGE" => '',
				"INITIATED_BY_TYPE" => UserToGroupTable::INITIATED_BY_GROUP,
				"INITIATED_BY_USER_ID" => $groupFields['OWNER_ID']
			], validationContext: $validationContext))
			{
				$successUserId[] = $userId;

				UserToGroup::addInfoToChat([
					'group_id' => $groupId,
					'user_id' => $userId,
					'action' => UserToGroup::CHAT_ACTION_IN,
					'role' => UserToGroupTable::ROLE_USER
				]);
			}
		}

		return $successUserId;
	}

	public static function updateGroupUsers($arFields): array
	{
		$groupId = $arFields['GROUP_ID'] ?? null;
		$userIdList = $arFields['USER_ID'] ?? null;
		$role = $arFields['ROLE'] ?? null;

		if ((int)$groupId <= 0)
		{
			throw new RestException('Wrong group ID');
		}

		if (!self::isCurrentUserAdmin())
		{
			throw new RestException('No permissions to update users role');
		}

		if (!in_array($role, [ UserToGroupTable::ROLE_MODERATOR, UserToGroupTable::ROLE_USER ], true))
		{
			throw new RestException('Incorrect role code');
		}

		if (
			(!is_array($userIdList) && (int)$userIdList <= 0)
			|| (is_array($userIdList) && count($userIdList) <= 0)
		)
		{
			throw new RestException('Wrong user IDs');
		}

		if (!is_array($userIdList))
		{
			$userIdList = [ $userIdList ];
		}

		$res = CSocNetGroup::getList([], ['ID' => $groupId], false, false, ['ID', 'OWNER_ID', 'TYPE']);
		$groupFields = $res->fetch();
		if (!is_array($groupFields))
		{
			throw new RestException('Socialnetwork group not found');
		}

		$relationsToUpdate = [];
		$resRelation = UserToGroupTable::getList([
			'filter' => ['=GROUP_ID' => $groupId, '@USER_ID' => $userIdList],
			'select' => ['ID', 'USER_ID', 'ROLE'],
		]);
		while ($relation = $resRelation->fetch())
		{
			if ($relation['ROLE'] !== $role && $relation['ROLE'] !== UserToGroupTable::ROLE_OWNER)
			{
				$relationsToUpdate[] = $relation;
			}
		}
		if ($relationsToUpdate === [])
		{
			return [];
		}
		$userIdList = array_column($relationsToUpdate, 'USER_ID');
		$useMembershipPolicy = !Loader::includeModule('extranet') && $groupFields['TYPE'] === Type::Collab->value;
		if ($useMembershipPolicy)
		{
			$preflight = ExternalMembershipValidator::validateUsers((int)$groupId, $userIdList, $role);
			if (!$preflight->isSuccess())
			{
				throw new RestException(implode('; ', $preflight->getErrorMessages()));
			}
		}
		$validationContext = $useMembershipPolicy ? ExternalMembershipValidationContext::create(
			(int)$groupId, $userIdList, $role,
		) : null;
		$successUserId = [];

		foreach ($relationsToUpdate as $relation)
		{
			if (CSocNetUserToGroup::update($relation['ID'], [
				"ROLE" => $role,
				"=DATE_UPDATE" => CDatabase::currentTimeFunction(),
			], $validationContext))
			{
				$successUserId[] = $relation['USER_ID'];
			}
		}

		return $successUserId;
	}

	public static function deleteGroupUsers($arFields): array
	{
		$groupId = $arFields['GROUP_ID'] ?? null;
		$userIdList = $arFields['USER_ID'] ?? null;

		if ((int)$groupId <= 0)
		{
			throw new RestException('Wrong group ID');
		}

		if (!self::isCurrentUserAdmin())
		{
			throw new RestException('No permissions to update users role');
		}

		if (
			(!is_array($userIdList) && (int)$userIdList <= 0)
			|| (is_array($userIdList) && count($userIdList) <= 0)
		)
		{
			throw new RestException('Wrong user IDs');
		}

		if (!is_array($userIdList))
		{
			$userIdList = [ $userIdList ];
		}

		$res = CSocNetGroup::getList(
			[],
			[
				'ID' => $groupId,
			],
			false,
			false,
			[ 'SCRUM_MASTER_ID' ]
		);
		$groupFields = $res->fetch();
		if (!is_array($groupFields))
		{
			throw new RestException('Socialnetwork group not found');
		}

		$successUserId = [];

		$resRelation = UserToGroupTable::getList(array(
			'filter' => array(
				'GROUP_ID' => $groupId,
				'@USER_ID' => $userIdList
			),
			'select' => array('ID', 'USER_ID', 'ROLE')
		));
		while ($relation = $resRelation->fetch())
		{
			if ($relation['ROLE'] === UserToGroupTable::ROLE_OWNER)
			{
				continue;
			}

			if ((int)$groupFields['SCRUM_MASTER_ID'] === (int)$relation['USER_ID'])
			{
				continue;
			}

			if (CSocNetUserToGroup::delete($relation['ID']))
			{
				$successUserId[] = $relation['USER_ID'];
			}
		}

		return $successUserId;
	}

	public static function getUserGroups($arFields, $n, $server): array
	{
		$res = CSocNetUserToGroup::getList(
			[ 'ID' => 'ASC' ],
			[
				'USER_ID' => self::getCurrentUserId(),
				'<=ROLE' => SONET_ROLES_USER
			],
			false,
			false,
			[ 'GROUP_ID', 'GROUP_NAME', 'ROLE', 'GROUP_IMAGE_ID' ]
		);

		$result = [];
		$files = [];
		while ($groupFields = $res->fetch())
		{
			if (!empty($groupFields['GROUP_NAME']))
			{
				$groupFields['GROUP_NAME'] = Emoji::decode($groupFields['GROUP_NAME']);
			}

			$groupFields['GROUP_IMAGE'] = '';
			$result[] = $groupFields;

			if ($groupFields['GROUP_IMAGE_ID'] > 0)
			{
				$files[] = (int)$groupFields['GROUP_IMAGE_ID'];
			}
		}

		if (
			!empty($result)
			&& ($extranetSiteId = self::getExtranetSiteId())
		)
		{
			$extranetWorkgroupIdList = [];
			$workgroupIdList = array_map(static function($item) { return $item['GROUP_ID']; }, $result);
			$res = \Bitrix\Socialnetwork\WorkgroupSiteTable::getList([
				'filter' => [
					'GROUP_ID' => $workgroupIdList,
					'SITE_ID' => $extranetSiteId
				],
				'select' => [ 'GROUP_ID' ]
			]);
			while ($workgroupSiteFields = $res->fetch())
			{
				$extranetWorkgroupIdList[] = (int)$workgroupSiteFields['GROUP_ID'];
			}

			if (!empty($extranetWorkgroupIdList))
			{
				foreach ($result as $key => $groupFields)
				{
					if (in_array((int)$groupFields['GROUP_ID'], $extranetWorkgroupIdList, true))
					{
						$result[$key]['IS_EXTRANET'] = 'Y';
					}
				}
			}
		}

		if (!empty($files))
		{
			$files = CRestUtil::getFile($files, [
				'width' => 150,
				'height' => 150,
			]);

			foreach ($result as $key => $groupFields)
			{
				if ($groupFields['GROUP_IMAGE_ID'] > 0)
				{
					$result[$key]['GROUP_IMAGE'] = $files[$groupFields['GROUP_IMAGE_ID']];
				}
			}
		}

		return $result;
	}

	public static function getGroupFeatureAccess($arFields)
	{
		$arSocNetFeaturesSettings = CSocNetAllowed::GetAllowedFeatures();

		$groupID = (int) ($arFields["GROUP_ID"] ?? null);
		$feature = trim((string) ($arFields["FEATURE"] ?? ''));
		$operation = trim((string) ($arFields["OPERATION"] ?? ''));

		if ($groupID <= 0)
		{
			throw new RestException("Wrong socialnetwork group ID");
		}

		if (
			$feature === ''
			|| !array_key_exists($feature, $arSocNetFeaturesSettings)
			|| !array_key_exists("allowed", $arSocNetFeaturesSettings[$feature])
			|| !in_array(SONET_ENTITY_GROUP, $arSocNetFeaturesSettings[$feature]["allowed"], true)
		)
		{
			throw new RestException("Wrong feature");
		}

		if (
			$operation === ''
			|| !array_key_exists("operations", $arSocNetFeaturesSettings[$feature])
			|| !array_key_exists($operation, $arSocNetFeaturesSettings[$feature]["operations"])
		)
		{
			throw new RestException("Wrong operation");
		}

		return CSocNetFeaturesPerms::CurrentUserCanPerformOperation(SONET_ENTITY_GROUP, $groupID, $feature, $operation);
	}

	private static function checkGroupFilter($arFilter)
	{
		if (!is_array($arFilter))
		{
			$arFilter = array();
		}
		else
		{
			foreach ($arFilter as $key => $value)
			{
				if (preg_match('/^([^a-zA-Z]*)(.*)/', $key, $matches))
				{
					$operation = $matches[1];
					$field = $matches[2];

					if (!in_array($operation, self::$arAllowedOperations, true))
					{
						unset($arFilter[$key]);
					}
					else
					{
						switch($field)
						{
							case 'DATE_CREATE':
							case 'DATE_ACTIVITY':
							case 'DATE_UPDATE':
								$arFilter[$key] = CRestUtil::unConvertDateTime($value);
								break;
							case 'IS_EXTRANET':
								if ($extranetSiteId = self::getExtranetSiteId())
								{
									if ($value === 'Y')
									{
										$arFilter['=SITE_ID'] = $extranetSiteId;
									}
									elseif ($value === 'N')
									{
										$arFilter['!=SITE_ID'] = $extranetSiteId;
									}
								}
								unset($arFilter[$key]);
								break;
							case 'CHECK_PERMISSIONS':
								unset($arFilter[$key]);
								break;
							default:
								break;
						}
					}
				}
			}
		}

		return $arFilter;
	}

	private static function getFile($fileId)
	{
		$arFile = CFile::GetFileArray($fileId);
		if (is_array($arFile))
		{
			return $arFile['SRC'];
		}

		return '';
	}

	private static function isAdmin(): bool
	{
		global $USER;
		return (
			$USER->isAdmin()
			|| (
				Loader::includeModule('bitrix24')
				&& CBitrix24::isPortalAdmin(self::getCurrentUserId())
			)
		);
	}

	public static function getGroupSubject($arFields, $n, $server)
	{
		$arOrder = $arFields['ORDER'] ?? null;
		if (!is_array($arOrder))
		{
			$arOrder = array("SORT" => "ASC");
		}

		$arFilter = [
			'SITE_ID' => (
				isset($arFields['SITE_ID'])
				&& !empty($arFields['SITE_ID'])
					? $arFields['SITE_ID']
					: CSite::getDefSite()
			)
		];

		if (
			isset($arFields['SUBJECT_ID'])
			&& (int)$arFields['SUBJECT_ID'] > 0
		)
		{
			$arFilter['ID'] = $arFields['SUBJECT_ID'];
		}

		$subjectIdList = [];
		$result = [];

		$resSubject = CSocNetGroupSubject::getList(
			$arOrder,
			$arFilter,
			false,
			self::getNavData($n),
			array("ID", "NAME")
		);
		while ($subjectFields = $resSubject->fetch())
		{
			$subjectIdList[] = $subjectFields['ID'];
			$result[$subjectFields['ID']] = $subjectFields;
		}

		if (!empty($subjectIdList))
		{
			$res = \Bitrix\Socialnetwork\WorkgroupSubjectSiteTable::getList([
				'filter' => [
					'@SUBJECT_ID' => $subjectIdList
				],
				'select' => ['SUBJECT_ID', 'SITE_ID']
			]);

			while ($subjectSiteFields = $res->Fetch())
			{
				if (
					isset($result[$subjectSiteFields['SUBJECT_ID']])
					&& is_array($result[$subjectSiteFields['SUBJECT_ID']])
				)
				{
					if (!isset($result[$subjectSiteFields['SUBJECT_ID']]['SITE_ID']))
					{
						$result[$subjectSiteFields['SUBJECT_ID']]['SITE_ID'] = [];
					}
					$result[$subjectSiteFields['SUBJECT_ID']]['SITE_ID'][] = $subjectSiteFields['SITE_ID'];
				}
			}
		}

		$result = array_values($result);

		return self::setNavData($result, $resSubject);
	}

	public static function updateGroupSubject($fields)
	{
		foreach ($fields as $key => $value)
		{
			if (in_array(mb_substr($key, 0, 1), [ '~', '=' ]))
			{
				unset($fields[$key]);
			}
		}

		$subjectId = $fields['SUBJECT_ID'] ?? null;
		unset($fields['SUBJECT_ID']);

		if ((int)$subjectId <= 0)
		{
			throw new RestException('Wrong group subject ID');
		}

		$arFilter = [
			'ID' => $subjectId
		];

		$dbRes = CSocNetGroupSubject::getList(array(), $arFilter);

		if (!($arGroupSubject = $dbRes->fetch()))
		{
			throw new RestException('Socialnetwork group subject not found');
		}

		if (!self::isCurrentUserAdmin())
		{
			throw new RestException('User has no permissions to update group subject');
		}

		$res = CSocNetGroupSubject::update($arGroupSubject["ID"], $fields);
		if ((int)$res <= 0)
		{
			throw new RestException('Cannot update group subject');
		}

		return $res;
	}

	public static function deleteGroupSubject($arFields): bool
	{
		$subjectId = $arFields['SUBJECT_ID'] ?? null;

		if ((int)$subjectId <= 0)
		{
			throw new RestException('Wrong group subject ID');
		}

		$arFilter = [
			'ID' => $subjectId,
		];

		$dbRes = CSocNetGroupSubject::getList(array(), $arFilter);
		$arGroupSubject = $dbRes->fetch();
		if (!is_array($arGroupSubject))
		{
			throw new RestException('Socialnetwork group subject not found');
		}

		$resSites = CSocNetGroupSubject::getSite($arGroupSubject['ID']);
		while ($siteFields = $resSites->fetch())
		{
			$count = CSocNetGroupSubject::getList(
				[],
				[
					'SITE_ID' => $siteFields['LID']
				],
				[] // count
			);
			if ($count <= 1)
			{
				throw new RestException('Cannot delete the sole group subject for site ('.$siteFields['LID'].')');
			}
		}

		if (!self::isCurrentUserAdmin())
		{
			throw new RestException('User has no permissions to delete group subject');
		}

		if (!CSocNetGroupSubject::delete($arGroupSubject["ID"]))
		{
			throw new RestException('Cannot delete group subject');
		}

		return true;
	}

	public static function addGroupSubject($fields): array
	{
		if (!self::isCurrentUserAdmin())
		{
			throw new RestException('User has no permissions to add group subject');
		}

		foreach ($fields as $key => $value)
		{
			if (in_array(mb_substr($key, 0, 1), [ '~', '=' ]))
			{
				unset($fields[$key]);
			}
		}

		if (empty($fields['SITE_ID']))
		{
			$fields['SITE_ID'] = [ CSite::getDefSite() ];
		}

		$result = (int)CSocNetGroupSubject::add($fields);

		if (!$result)
		{
			throw new RestException('Socialnetwork group subject hasn\'t been added');
		}

		return [
			'SUBJECT_ID' => $result,
		];
	}

	private static function getCurrentUserId(): int
	{
		global $USER;

		return (int)$USER->getId();
	}

	private static function isCurrentUserAdmin(): bool
	{
		static $value = null;
		if ($value === null)
		{
			$value = CSocNetUser::isCurrentUserModuleAdmin(SITE_ID, false);
		}

		return $value;
	}

	public static function getCurrentUserType(): string
	{
		$result = '';

		if (!Loader::includeModule('intranet'))
		{
			return $result;
		}

		$res = \Bitrix\Intranet\UserTable::getList([
			'filter' => [
				'=ID' => self::getCurrentUserId(),
			],
			'select' => [ 'USER_TYPE' ],
		]);
		if ($userFields = $res->fetch()
		)
		{
			$result = $userFields['USER_TYPE'];
		}

		return $result;
	}

	public static function getExtranetSiteId()
	{
		static $result = null;

		if ($result === null)
		{
			$result = (ModuleManager::isModuleInstalled('extranet') ? Option::get('extranet', 'extranet_site') : false);
		}

		return $result;
	}
}

class CSocNetLogBlogPostRestProxy
{
	public static function processEvent(array $arParams, array $arHandler)
	{
		static $processedIdList = array();

		if (!Loader::includeModule('blog'))
		{
			return false;
		}

		$eventName = $arHandler['EVENT_NAME'];

		$appKey = $arHandler['APP_ID'].$arHandler['APPLICATION_TOKEN'];
		if (!isset($processedIdList[$appKey]))
		{
			$processedIdList[$appKey] = array();
		}

		switch(mb_strtolower($eventName))
		{
			case 'onlivefeedpostadd':
			case 'onlivefeedpostupdate':
			case 'onlivefeedpostdelete':

				$id = 0;

				if (mb_strtolower($eventName) === 'onlivefeedpostadd')
				{
					$fields = isset($arParams[0]) && is_array($arParams[0])? $arParams[0] : array();
					$id = (int)($fields['ID'] ?? 0);
				}
				elseif (in_array(mb_strtolower($eventName), array('onlivefeedpostupdate', 'onlivefeedpostdelete')))
				{
					$id = (int)($arParams[0] ?? 0);
					$fields = isset($arParams[1]) && is_array($arParams[1])? $arParams[1] : array();
				}

				if ($id <= 0)
				{
					throw new RestException('Could not find livefeed entity ID in fields of event "' . $eventName . '"');
				}

				if (
					mb_strtolower($eventName) === 'onlivefeedpostupdate'
					&& in_array($id, $processedIdList[$appKey], true)
				)
				{
					throw new RestException('ID ' . $id . 'has already been processed');
				}

				if (in_array(mb_strtolower($eventName), array('onlivefeedpostadd', 'onlivefeedpostupdate')))
				{
					$processedIdList[$appKey][] = $id;
				}

				if (
					!isset($fields['SOURCE_ID'], $fields['EVENT_ID'])
					&& mb_strtolower($eventName) === 'onlivefeedpostupdate'
				)
				{
					$res = \Bitrix\Socialnetwork\LogTable::getList(array(
						'filter' => array(
							'ID' => $id
						),
						'select' => array('EVENT_ID', 'SOURCE_ID')
					));

					if ($logFields = $res->fetch())
					{
						$sourceId = (int)($logFields['SOURCE_ID'] ?? 0);
						$logEventId = $logFields['EVENT_ID'] ?? false;
					}
				}
				else
				{
					$sourceId = isset($fields['SOURCE_ID']) ? (int)$fields['SOURCE_ID'] : 0;
					$logEventId = $fields['EVENT_ID'] ?? false;
				}

				if (in_array($logEventId, \Bitrix\Blog\Integration\Socialnetwork\Log::getEventIdList(), true))
				{
					if ($sourceId <= 0)
					{
						throw new RestException('Could not find livefeed source ID in fields of event "' . $eventName . '"');
					}

					return array('FIELDS' => array('POST_ID' => $sourceId));
				}

				throw new RestException('The event "' . $logEventId .'" is not processed by the log.blogpost REST events');
			default:
				throw new RestException("Incorrect handler ID");
		}
	}
}

class CSocNetGroupRestProxy
{
	public static function processEvent(array $arParams, array $arHandler): array
	{
		static $processedIdList = array();

		$eventName = $arHandler['EVENT_NAME'];

		$appKey = $arHandler['APP_ID'].$arHandler['APPLICATION_TOKEN'];
		if (!isset($processedIdList[$appKey]))
		{
			$processedIdList[$appKey] = array();
		}

		switch (mb_strtolower($eventName))
		{
			case 'onsonetgroupadd':
			case 'onsonetgroupupdate':
			case 'onsonetgroupdelete':

				$id = (int)($arParams[0] ?? 0);

				if ($id <= 0)
				{
					throw new RestException('Could not find sonet group ID in fields of event "' . $eventName . '"');
				}

				if (
					mb_strtolower($eventName) === 'onsonetgroupupdate'
					&& in_array($id, $processedIdList[$appKey], true)
				)
				{
					throw new RestException('ID ' . $id .' has already been processed');
				}

				if (in_array(mb_strtolower($eventName), array('onsonetgroupadd', 'onsonetgroupupdate')))
				{
					$processedIdList[$appKey][] = $id;
				}

				return array('FIELDS' => array('ID' => $id));
			default:
				throw new RestException("Incorrect handler ID");
		}
	}
}

class CSocNetGroupSubjectRestProxy
{
	public static function processEvent(array $arParams, array $arHandler): array
	{
		static $processedIdList = array();

		$eventName = $arHandler['EVENT_NAME'];

		$appKey = $arHandler['APP_ID'].$arHandler['APPLICATION_TOKEN'];
		if (!isset($processedIdList[$appKey]))
		{
			$processedIdList[$appKey] = array();
		}

		switch(mb_strtolower($eventName))
		{
			case 'onsonetgroupsubjectadd':
			case 'onsonetgroupsubjectupdate':
			case 'onsonetgroupsubjectdelete':

				$id = (int)($arParams[0] ?? 0);

				if ($id <= 0)
				{
					throw new RestException('Could not find sonet group subject ID in fields of event "' . $eventName . '"');
				}

				if (
					mb_strtolower($eventName) === 'onsonetgroupsubjectupdate'
					&& in_array($id, $processedIdList[$appKey], true)
				)
				{
					throw new RestException('ID '. $id . 'has already been processed');
				}

				if (in_array(mb_strtolower($eventName), array('onsonetgroupsubjectadd', 'onsonetgroupsubjectupdate')))
				{
					$processedIdList[$appKey][] = $id;
				}

				return array('FIELDS' => array('ID' => $id));
			default:
				throw new RestException("Incorrect handler ID");
		}
	}
}
