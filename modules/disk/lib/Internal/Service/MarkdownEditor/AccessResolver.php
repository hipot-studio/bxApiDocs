<?php

declare(strict_types=1);

namespace Bitrix\Disk\Internal\Service\MarkdownEditor;

use Bitrix\Disk\BaseObject;
use Bitrix\Disk\ExternalLink;
use Bitrix\Disk\File;
use Bitrix\Disk\Internal\Access\UnifiedLink\UnifiedLinkUserAccessResolver;
use Bitrix\Disk\Internal\Service\ExternalLink\ExternalLinkOpenPolicy;
use Bitrix\Disk\Internal\Service\ExternalLink\ExternalLinkPasswordService;
use Bitrix\Disk\Internal\Service\UnifiedLink\UnifiedLinkAccessService;
use Bitrix\Disk\Security\SecurityContext;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Error;
use Bitrix\Main\Result;

/**
 * The one answer to "who edits this Markdown file and may they", asked by the page, by every action of editing
 * and once more under the lock of the row of the object.
 *
 * A portal user edits by a right of their own or by the level "edit" of the unified link; the unified link is
 * taken into account only when the code of the file was presented, and only for employees and members of the
 * collab of the storage, as the html editor does. Whoever came by a public link, an employee included, edits by
 * a live link whose object is alive, when the standard check of Disk gives the level "edit" by that link; the
 * standard check asks the password of the link of everyone but employees and collabers. Whoever came by a link
 * has no security context.
 */
class AccessResolver
{
	public const ERROR_FEATURE_DISABLED = 'feature_disabled';
	public const ERROR_ACCESS_DENIED = 'access_denied';

	public function __construct(
		private readonly ?ExternalLinkPasswordService $passwordService = null,
		private readonly ?ExternalLinkOpenPolicy $openPolicy = null,
		private readonly ?UnifiedLinkAccessService $linkAccessService = null,
	)
	{
	}

	/**
	 * @return Result data['identity'] is {@see EditorIdentity}
	 */
	public function resolve(
		File $file,
		int $userId,
		?string $uniqueCode = null,
		?ExternalLink $link = null,
	): Result
	{
		$realFile = $file->getRealObject();
		if (!$realFile instanceof File || $realFile->isDeleted())
		{
			return $this->error(self::ERROR_ACCESS_DENIED);
		}

		if (!EditPolicy::isEditableSource($realFile))
		{
			return $this->error(self::ERROR_FEATURE_DISABLED);
		}

		$identity = $link === null
			? $this->resolveByRights($realFile, $userId, $uniqueCode)
			: $this->resolveByExternalLink($realFile, $userId, $link)
		;
		if ($identity === null)
		{
			return $this->error(self::ERROR_ACCESS_DENIED);
		}

		return (new Result())->setData(['identity' => $identity]);
	}

	/**
	 * The security context of a portal user for the real file, the unified link taken into account the same way
	 * as for editing: only with the code of the file presented and only for those the unified link serves.
	 */
	public function getSecurityContext(File $file, int $userId, ?string $uniqueCode = null): ?SecurityContext
	{
		if ($userId <= 0)
		{
			return null;
		}

		return $this->getSecurityContextBy($file, $userId, $this->isByUnifiedLink($file, $userId, $uniqueCode));
	}

	private function getSecurityContextBy(File $file, int $userId, bool $byUnifiedLink): ?SecurityContext
	{
		return $file->getStorage()?->getSecurityContext($userId, $byUnifiedLink);
	}

	private function resolveByRights(File $file, int $userId, ?string $uniqueCode): ?EditorIdentity
	{
		if ($userId <= 0)
		{
			return null;
		}

		$byUnifiedLink = $this->isByUnifiedLink($file, $userId, $uniqueCode);
		$securityContext = $this->getSecurityContextBy($file, $userId, $byUnifiedLink);
		if ($securityContext === null || !$file->canUpdate($securityContext))
		{
			return null;
		}

		return new EditorIdentity(
			userId: $userId,
			file: $file,
			securityContext: $securityContext,
			uniqueCode: $byUnifiedLink ? $uniqueCode : null,
		);
	}

	private function resolveByExternalLink(File $file, int $userId, ExternalLink $link): ?EditorIdentity
	{
		// The model handed in may be stale: a deleted or changed link must not keep granting editing.
		$freshLink = ExternalLink::loadById((int)$link->getId());
		if (!$freshLink instanceof ExternalLink)
		{
			return null;
		}

		// The standard check binds the link to the file but does not look at the object it was published for.
		$linkObject = $freshLink->getObject();
		if (!$linkObject instanceof BaseObject || $linkObject->isDeleted())
		{
			return null;
		}

		if (!$this->getOpenPolicy()->canOpenByPortalPolicy($freshLink))
		{
			return null;
		}

		$level = $this->getLinkAccessService()->check($file, userId: $userId, externalLink: $freshLink);
		if (!$level->canEdit())
		{
			return null;
		}

		// The standard check takes an anonymous for the current user, and the resolver is asked for the editor of
		// a session too: an anonymous editor must have passed the password whoever the current user is.
		if (
			$userId <= 0
			&& $freshLink->hasPassword()
			&& !$this->getPasswordService()->isConfirmed($freshLink)
		)
		{
			return null;
		}

		return new EditorIdentity(
			userId: $userId,
			file: $file,
			externalLink: $freshLink,
		);
	}

	private function isByUnifiedLink(File $file, int $userId, ?string $uniqueCode): bool
	{
		return $this->hasMatchingUniqueCode($file, $uniqueCode)
			&& (new UnifiedLinkUserAccessResolver($userId))->canUseUnifiedLink($file)
		;
	}

	private function hasMatchingUniqueCode(File $file, ?string $uniqueCode): bool
	{
		return $uniqueCode !== null
			&& $uniqueCode !== ''
			&& hash_equals((string)$file->getUniqueCode(), $uniqueCode)
		;
	}

	private function getOpenPolicy(): ExternalLinkOpenPolicy
	{
		return $this->openPolicy ?? ServiceLocator::getInstance()->get(ExternalLinkOpenPolicy::class);
	}

	private function getLinkAccessService(): UnifiedLinkAccessService
	{
		return $this->linkAccessService ?? ServiceLocator::getInstance()->get(UnifiedLinkAccessService::class);
	}

	private function getPasswordService(): ExternalLinkPasswordService
	{
		return $this->passwordService ?? ServiceLocator::getInstance()->get(ExternalLinkPasswordService::class);
	}

	private function error(string $code): Result
	{
		return (new Result())->addError(new Error($code, $code));
	}
}
