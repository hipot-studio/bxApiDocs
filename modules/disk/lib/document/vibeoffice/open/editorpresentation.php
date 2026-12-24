<?php

declare(strict_types=1);

namespace Bitrix\Disk\Document\Vibeoffice\Open;

use Bitrix\Disk\Analytics\Enum\DocumentTypeEnum;
use Bitrix\Disk\Controller\DocumentService;
use Bitrix\Disk\Controller\Vibeoffice;
use Bitrix\Disk\Document\Models\DocumentSession;
use Bitrix\Disk\Document\Models\GuestUser;
use Bitrix\Disk\Document\Online\PublicPullConfigurator;
use Bitrix\Disk\Document\Online\UserInfoToken;
use Bitrix\Disk\Document\Vibeoffice\HostDocumentKey;
use Bitrix\Disk\Driver;
use Bitrix\Disk\Internal\Access\DownloadAccess;
use Bitrix\Disk\Internal\Repository\UnifiedLinkAccessRepository;
use Bitrix\Disk\Public\Provider\ExternalLinkProvider;
use Bitrix\Disk\Security\DiskSecurityContext;
use Bitrix\Disk\Internal\Service\DocumentHeader\HeaderCompositionService;
use Bitrix\Disk\Internal\Service\DocumentHeader\OpeningContextFactory;
use Bitrix\Disk\Internal\Service\UnifiedLink\ExternalLinkContext;
use Bitrix\Disk\Internal\Service\UnifiedLink\UnifiedLinkAccessService;
use Bitrix\Disk\Internal\Service\UnifiedLink\UnifiedLinkUrl;
use Bitrix\Disk\Public\Service\UnifiedLink\UrlGenerator;
use Bitrix\Disk\User;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Engine\CurrentUser;

final class EditorPresentation
{
	/** Only the component that has just resolved this entry supplies its public action URLs. */
	public static function forShell(
		EntryAdmission $source,
		array $entry,
		string $downloadUrl,
		?string $guestEditUrl,
		?string $folderViewUrl,
	): array
	{
		$userId = (int)CurrentUser::get()->getId();
		$user = $userId > 0 ? User::getById($userId) : GuestUser::create();
		$onlineId = $user instanceof GuestUser ? $user->getUniqueId() : $userId;
		$file = $source->file;
		$realId = (int)$file->getRealObjectId();
		$content = $source->version ?? $file;
		$pull = new PublicPullConfigurator();
		$hasPull = !$pull->getErrors();
		$short = $source->shortLink;

		return [
			'object' => [
				'id' => $realId,
				'name' => (string)$content->getName(),
				'size' => (int)$content->getSize(),
				'uniqueCode' => $source->channel === 'unified' && $source->link === null ? ($entry['uniqueCode'] ?? '') : '',
				'docType' => DocumentTypeEnum::getByExtension((string)$content->getExtension())?->value,
			],
			'attachedObject' => ['id' => $source->attachment ? (int)$source->attachment->getId() : null],
			'currentUser' => !$user instanceof User ? null : [
				'id' => $onlineId,
				'name' => $user->getFormattedName(),
				'avatar' => $user->getAvatarSrc(),
				'infoToken' => UserInfoToken::generateTimeLimitedToken($onlineId, $realId),
			],
			'externalLinkMode' => $source->channel === 'external',
			'linkToView' => self::viewUrl($source, $entry, $folderViewUrl),
			'linkToDownload' => self::localUrl($downloadUrl),
			'linkToEdit' => $guestEditUrl,
			'shortLink' => $short ? ['url' => $short->getCanonicalUrl(), 'code' => $short->getCode(), 'sessid' => bitrix_sessid()] : null,
			'pullConfig' => $hasPull ? $pull->getConfig($realId) : null,
			'publicChannel' => $hasPull ? $pull->getChannel($realId)->getSignedPublicId() : null,
			'historyEnabled' => false,
		];
	}

	private static function viewUrl(EntryAdmission $source, array $entry, ?string $folderViewUrl): string
	{
		if ($source->shortLink !== null)
		{
			return $source->shortLink->getCanonicalUrl();
		}

		$urls = Driver::getInstance()->getUrlManager();
		if ($source->channel === 'external')
		{
			if (isset($entry['objectId']))
			{
				return self::localUrl($folderViewUrl);
			}
			return $urls->getUrlExternalLink([
				'hash' => $source->link->getHash(), 'action' => 'default', UrlGenerator::QUERY_PARAM_EXACT_MODE => 'Y',
			]);
		}
		if ($source->channel === 'unified')
		{
			$options = ['noRedirect' => true, 'exactMode' => true];
			foreach (['attachedId', 'versionId'] as $field)
			{
				if (isset($entry[$field]))
				{
					$options[$field] = $entry[$field];
				}
			}
			if ($source->link !== null)
			{
				$options['additionalQueryParams'][ExternalLinkContext::getParameterName()] = $entry['externalLinkContext'];
			}
			return $urls->getUnifiedLink($source->file, $options);
		}

		return (string)(new Vibeoffice())->getActionUri('loadDocumentViewer', $entry);
	}

	public static function localUrl(?string $url): string
	{
		return $url !== null && preg_match('#^/(?!/)[^\\\\\x00-\x20\x7f]*$#D', $url) === 1 ? $url : '';
	}

	/** Called only with the entry checked after platform open and its freshly verified download grant. */
	public static function forAcceptedSession(
		EntryAdmission $source, DocumentSession $session, bool $canDownload, ?string $pageDownloadProof = null,
	): array
	{
		$empty = ['headerComposition' => null, 'linkToDownload' => ''];
		$userId = (int)CurrentUser::get()->getId();
		if (!$session->belongsToUser($userId ?: GuestUser::GUEST_USER_ID))
		{
			return $empty;
		}
		try
		{
			$download = $source->channel === 'external'
				? self::externalDownloadUrl($source, $pageDownloadProof, $userId)
				: ($canDownload ? self::acceptedDownloadUrl($source, $session) : '');
			return self::headerOptions($source, $session, $userId, $download);
		}
		catch (\Throwable)
		{
			// A failure to compose optional page controls cannot turn a completed platform open into another send.
			return $empty;
		}
	}

	private static function acceptedDownloadUrl(EntryAdmission $source, DocumentSession $session): string
	{
		$url = (string)(new DocumentService())->getActionUri('downloadDocument', [
			'documentSessionId' => $session->getId(),
			'documentSessionHash' => $session->getExternalHash(),
		]);
		if ($source->channel !== 'unified')
		{
			return $url;
		}
		$locator = ServiceLocator::getInstance();
		$access = $locator->get(UnifiedLinkAccessService::class);
		$uls = $session->isVersion()
			? $access->getUlsForVersion($session->getObjectId(), $session->getVersionId())
			: $access->getUlsForObjectId($session->getObjectId());
		return $locator->get(UnifiedLinkUrl::class)->addUlsToUrl($url, $uls);
	}

	public static function externalDownloadUrl(EntryAdmission $source, ?string $proof, int $userId): string
	{
		$url = PageDownloadProof::restore($source, $proof);
		if ($url === '' || $source->link === null)
		{
			return '';
		}

		// Recreate the page's effective security context after platform I/O. A cached action from the
		// initial page or a helper grant to edit the document is not a permission to show this URL.
		$file = $source->file;
		$realId = (int)$file->getRealObjectId();
		$locator = ServiceLocator::getInstance();
		$locator->get(ExternalLinkProvider::class)->forgetUnifiedLinkAccessCheck($realId);
		UnifiedLinkAccessRepository::forgetCachedLevel($realId);
		$security = $file->getStorage()?->getProxyType()->getSecurityContextByUser($userId);
		if ($security instanceof DiskSecurityContext)
		{
			$security->checkUnifiedLink(true);
		}
		return $locator->get(DownloadAccess::class)->checkExternalLinkPage($file, $source->link, $security) ? $url : '';
	}

	private static function headerOptions(EntryAdmission $source, DocumentSession $session, int $userId, string $downloadUrl): array
	{
		$locator = ServiceLocator::getInstance();
		$context = $locator->get(OpeningContextFactory::class)->fromDocumentSession(
			documentSession: $session,
			userId: $userId,
			hasUnifiedLinkProof: $source->channel === 'unified',
			downloadUrl: $downloadUrl,
			shortLinkOpening: $source->shortLink,
		);

		return [
			'headerComposition' => $locator->get(HeaderCompositionService::class)->composeForPage($context, $userId),
			'linkToDownload' => $downloadUrl,
		];
	}

	public static function sessionDetails(DocumentSession $session): array
	{
		return [
			'isStableView' => $session->isView() && HostDocumentKey::isStable(HostDocumentKey::resolve($session)),
			'contentVersionSnapshot' => $session->getContentVersionSnapshot(),
			'isHistoricalVersion' => $session->isVersion(),
		];
	}
}
