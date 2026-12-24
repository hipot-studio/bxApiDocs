<?php

declare(strict_types=1);

namespace Bitrix\Disk\Document\Vibeoffice\Open;

use Bitrix\Disk\Document\Models\DocumentService;
use Bitrix\Disk\Document\Models\DocumentSession;
use Bitrix\Disk\Document\Models\GuestUser;
use Bitrix\Disk\Document\OnlyOffice\Editor\ConfigBuilder;
use Bitrix\Disk\Document\Vibeoffice\DocumentSessionManager;
use Bitrix\Disk\Document\Vibeoffice\DocumentStateRepository;
use Bitrix\Disk\Document\Vibeoffice\SharedEditingSchema;
use Bitrix\Disk\Document\Vibeoffice\Models\PlatformSessionTable;
use Bitrix\Disk\Document\Vibeoffice\OpenAttemptState;
use Bitrix\Disk\Document\Vibeoffice\SessionRegistry;
use Bitrix\Disk\Document\Vibeoffice\SharedEditingAccess;
use Bitrix\Disk\Document\Vibeoffice\SharedSessionScope;
use Bitrix\Disk\Driver;
use Bitrix\Disk\ExternalLink;
use Bitrix\Disk\File;
use Bitrix\Disk\Folder;
use Bitrix\Disk\Internal\Service\UnifiedLink\ExternalLinkContext;
use Bitrix\Disk\Internal\Service\UnifiedLink\Render\UnifiedLinkRenderer;
use Bitrix\Disk\Internal\Service\UnifiedLink\ShortLinkOpening;
use Bitrix\Main\Engine\CurrentUser;
use Bitrix\Main\HttpResponse;

final class SessionEntry
{
	/** A legacy internal opening, if supplied, must already have passed RestartTarget::restore. */
	public static function resolve(
		?DocumentSession $session,
		string $mode,
		bool $allowNativeView = false,
		?array $legacyInternal = null,
		?int $editorMode = null,
	): ?EntryShell
	{
		if (!$session || (!$session->isView() && !$session->isEdit()) || $session->getService() !== DocumentService::Vibeoffice
			|| $session->getContext()?->getObjectId() !== (int)$session->getObjectId()
			|| (int)$session->getContext()?->getExternalLinkId() !== (int)$session->getExternalLinkId())
		{
			return null;
		}
		$user = CurrentUser::get();
		$userId = (int)$user->getId();
		$own = $session->belongsToUser($userId ?: GuestUser::GUEST_USER_ID);
		$vo = DocumentSessionManager::extractVoMetadata($session);
		$selection = null;
		if ($legacyInternal !== null)
		{
			if (!$own || ($legacyInternal['channel'] ?? null) !== 'internal' || $session->getExternalLinkId())
			{
				return null;
			}
			$selection = self::locator('internal', 'internal', (int)$session->getObjectId(), $session);
			if ($selection === null)
			{
				return null;
			}
		}

		$independentView = false;
		$editingBinding = null;
		$closedEdit = false;
		if (array_key_exists('viewKey', $vo))
		{
			$token = OpenAttemptState::readLastToken($vo);
			$row = $own && $token && SharedEditingSchema::isReady()
				? PlatformSessionTable::query()->setSelect(SharedEditingSchema::sessionFields())->where('OPEN_TOKEN', $token)->fetch()
				: null;
			if (!$row || !in_array($row['STATUS'], [PlatformSessionTable::STATUS_PENDING, PlatformSessionTable::STATUS_ACTIVE], true)
				|| !SharedSessionScope::matchesViewBinding($session, $row) || !EntryAdmission::canRetainView($session, $row))
			{
				return null;
			}
			$context = SharedSessionScope::access($row)['context'];
			if (!is_string($context['channel'] ?? null) || !is_string($context['sourceType'] ?? null) || empty($context['sourceObjectId']))
			{
				return null;
			}
			$selection ??= self::locator($context['channel'], $context['sourceType'], (int)$context['sourceObjectId'], $session);
		}
		elseif ($session->isEdit() && ($editingBinding = SessionRegistry::findMatchingBinding($session)) !== null)
		{
			$access = SharedSessionScope::access($editingBinding);
			// A closed binding identifies the source, but a fresh admission must open the editor.
			$closedEdit = $editingBinding['STATUS'] === PlatformSessionTable::STATUS_TERMINATED;
			if (!$own || !$access || !(new SharedEditingAccess())->isCurrentVisitor($access)
				|| !in_array($editingBinding['STATUS'], [
					PlatformSessionTable::STATUS_PENDING, PlatformSessionTable::STATUS_ACTIVE, PlatformSessionTable::STATUS_TERMINATED,
				], true)
				|| (int)$editingBinding['ACCESS_REVOKE_STATE'] !== 0
				|| ($access['expiresAt'] !== null && $access['expiresAt']->getTimestamp() <= time()))
			{
				return null;
			}
			if ($selection === null && $access['sourceType'] === 'unified')
			{
				$link = ExternalLink::loadById($access['sourceId']);
				$opening = $link ? ShortLinkOpening::resolve((string)$link->getShortCode()) : null;
				if (!$opening || (int)$opening->getExternalLink()->getId() !== $access['sourceId'])
				{
					return null;
				}
				$renderer = new UnifiedLinkRenderer(
					$opening->getFile(), version: $opening->getVersion(), currentUser: $user,
					externalLink: $link, shortLinkOpening: $opening,
				);
				$channel = $renderer->resolveExternalLinkForHandler() === null ? 'unified' : 'external';
				$selection = [$channel, ['code' => $opening->getCode()]];
			}
			if ($selection === null)
			{
				$confirmations = $access['context']['confirmationFingerprints'] ?? [];
				$type = $access['sourceType'];
				$channel = match (true)
				{
					$type === 'external' => isset($confirmations['classicLink']) ? 'unified' : 'external',
					isset($confirmations['unifiedLink']) => 'unified',
					in_array($type, ['internal', 'attached'], true) => 'internal',
					default => null,
				};
				$selection = $channel === null ? null : self::locator($channel, $type, (int)$session->getObjectId(), $session);
			}
		}
		else
		{
			if (SessionRegistry::hasSharedBindingRecord($session)
				|| ($session->isEdit() && (new DocumentStateRepository())->hasSharedEditMarker((int)$session->getObjectId())))
			{
				return null;
			}
			if ($selection === null && ($own || $allowNativeView) && $userId > 0 && !$session->getExternalLinkId())
			{
				// Old addresses without a source may still use the current native ACL, including a covered attachment.
				$selection = self::locator('internal', 'internal', (int)$session->getObjectId(), $session);
				$independentView = !$own;
			}
		}
		if ($selection === null)
		{
			return null;
		}
		[$channel, $entry] = $selection;
		$source = EntryAdmission::resolve($channel, $entry, $user, readOnly: true);
		if (!$source || (int)$source->file->getRealObjectId() !== (int)$session->getObjectId()
			|| (int)$source->attachment?->getId() !== (int)$session->getContext()?->getAttachedObjectId()
			|| (int)$source->link?->getId() !== (int)$session->getExternalLinkId()
			|| (int)$source->version?->getId() !== (int)$session->getVersionId()
			|| ($editingBinding !== null && !$source->matchesEditingEntry($session, $editingBinding))
			|| (array_key_exists('viewKey', $vo) && ($vo['viewEntry'] ?? null) !== $source->viewFingerprint()))
		{
			return null;
		}

		$guestEdit = null;
		if ($channel === 'external' && $userId <= 0 && $source->version === null && $source->link?->allowEdit()
			&& !($source->link->getObject() instanceof Folder) && ($source->shortLink === null || $source->shortLink->allowsEditBySource()))
		{
			$guestEdit = $source->shortLink?->getCanonicalUrl() ?? Driver::getInstance()->getUrlManager()->getUrlExternalLink([
				'hash' => $source->link->getHash(), 'action' => 'goToEdit',
			]);
		}
		$visualMode = $own ? ($editorMode ?? $vo[DocumentSessionManager::CONTEXT_VO_EDITOR_MODE_KEY] ?? null) : null;
		return new EntryShell(
			$channel, $entry,
			$own && !$independentView ? $mode : 'view',
			$own && !$independentView && !$closedEdit ? $session : null,
			guestEditUrl: $guestEdit,
			editorMode: $visualMode === ConfigBuilder::VISUAL_MODE_COMPACT ? $visualMode : ConfigBuilder::VISUAL_MODE_USUAL,
		);
	}

	private static function locator(string $channel, string $type, int $sourceId, DocumentSession $session): ?array
	{
		$attachment = (int)$session->getContext()?->getAttachedObjectId();
		$version = (int)$session->getVersionId();
		$linkId = (int)$session->getExternalLinkId();
		$file = File::loadById($sourceId);
		if (!$file || (int)$file->getRealObjectId() !== (int)$session->getObjectId())
		{
			return null;
		}
		if ($channel === 'internal')
		{
			return $linkId || !in_array($type, ['internal', 'attached'], true) ? null : [
				$channel, array_filter(['objectId' => $sourceId, 'attachedObjectId' => $attachment, 'versionId' => $version]),
			];
		}
		if (!in_array($channel, ['unified', 'external'], true))
		{
			return null;
		}
		$link = $linkId ? ExternalLink::loadById($linkId) : null;
		if ($linkId && !$link)
		{
			return null;
		}
		if ($type === 'unified')
		{
			$code = $link?->getShortCode();
			return $code ? [$channel, ['code' => $code]] : null;
		}
		if ($channel === 'external')
		{
			if ($type !== 'external' || !$link || $attachment)
			{
				return null;
			}
			$entry = ['hash' => $link->getHash()];
			if ($link->getObject() instanceof Folder)
			{
				$entry['objectId'] = $sourceId;
			}
			return [$channel, $entry];
		}
		$code = $file->getStoredUniqueCode();
		if (!$code || !in_array($type, ['internal', 'attached', 'external'], true) || ($type === 'external') !== ($link !== null))
		{
			return null;
		}
		$entry = array_filter(['uniqueCode' => $code, 'attachedId' => $attachment, 'versionId' => $version]);
		if ($link !== null)
		{
			if (!$file->getRealObject()?->getStoredUniqueCode())
			{
				return null;
			}
			$entry['externalLinkContext'] = ExternalLinkContext::create($link, $file, $attachment, $version);
		}
		return [$channel, $entry];
	}

	public static function render(?EntryShell $entry): HttpResponse
	{
		$response = new HttpResponse();
		$response->addHeader('Cache-Control', 'no-store');
		$response->setContent((string)$GLOBALS['APPLICATION']->includeComponent('bitrix:ui.sidepanel.wrapper', '', [
			'RETURN_CONTENT' => true, 'POPUP_COMPONENT_NAME' => 'bitrix:disk.file.editor-vibeoffice',
			'POPUP_COMPONENT_TEMPLATE_NAME' => '', 'POPUP_COMPONENT_PARAMS' => ['OPEN_SHELL' => $entry ?? new EntryShell('internal', [], 'view')],
			'PLAIN_VIEW' => true, 'IFRAME_MODE' => true, 'PREVENT_LOADING_WITHOUT_IFRAME' => false, 'USE_PADDING' => false,
		]));
		return $response;
	}
}
