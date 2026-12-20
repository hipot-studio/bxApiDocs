<?php
declare(strict_types=1);

namespace Bitrix\Disk\Public\Service\UnifiedLink\Render;

use Bitrix\Disk\AttachedObject;
use Bitrix\Disk\File;
use Bitrix\Disk\Internal\Access\UnifiedLink\UnifiedLinkAccessLevel;
use Bitrix\Disk\Internal\Service\HtmlViewerPolicy;
use Bitrix\Disk\Internal\Service\UnifiedLink\Render\ClientContext;
use Bitrix\Disk\Internal\Service\UnifiedLink\Render\RenderResult;
use Bitrix\Disk\Internal\Service\UnifiedLink\Render\UnifiedLinkRenderer;
use Bitrix\Disk\Version;
use Bitrix\Main\Engine\CurrentUser;
use Bitrix\Main\NotImplementedException;
use Bitrix\Main\SystemException;

class MobileUnifiedLinkRenderer
{
	/**
	 * @param File $file
	 * @param AttachedObject|null $attachedObject
	 * @param Version|null $version
	 * @param CurrentUser $currentUser
	 * @return RenderResult
	 */
	public static function render(
		File $file,
		?AttachedObject $attachedObject,
		?Version $version,
		CurrentUser $currentUser,
	): RenderResult
	{
		$renderer = new UnifiedLinkRenderer(
			baseObject: $file,
			attachedObject: $attachedObject,
			version: $version,
			currentUser: $currentUser,
			client: ClientContext::Mobile,
		);

		return $renderer->render();
	}

	/**
	 * The dedicated viewer preserves the reader's actual access and caps editing to viewing.
	 * A render level overrides the checked right, so denied readers must keep their denial.
	 *
	 * @param File $file
	 * @param CurrentUser $currentUser
	 * @return RenderResult
	 */
	public static function renderHtmlViewer(File $file, CurrentUser $currentUser): RenderResult
	{
		if (!HtmlViewerPolicy::isViewable($file))
		{
			return new RenderResult(UnifiedLinkRenderer::renderAccessDeniedPage(), 403);
		}

		$renderer = new UnifiedLinkRenderer(
			baseObject: $file,
			attachedObject: null,
			version: null,
			currentUser: $currentUser,
			client: ClientContext::Mobile,
		);

		$accessLevel = $renderer->getAccessLevel();

		return $renderer->render(
			$accessLevel === UnifiedLinkAccessLevel::Edit ? UnifiedLinkAccessLevel::Read : $accessLevel,
		);
	}

	/**
	 * @param string $uniqueCode
	 * @param CurrentUser $currentUser
	 * @return RenderResult
	 */
	public static function renderHtmlViewerByUniqueCode(string $uniqueCode, CurrentUser $currentUser): RenderResult
	{
		$file = File::loadByUniqueCode($uniqueCode);

		if (!$file)
		{
			return new RenderResult(UnifiedLinkRenderer::renderAccessDeniedPage(), 403);
		}

		return self::renderHtmlViewer($file, $currentUser);
	}

	/**
	 * @param string $uniqueCode
	 * @param int $attachedObjectId
	 * @param int $versionId
	 * @param CurrentUser $currentUser
	 * @return RenderResult
	 * @throws NotImplementedException
	 */
	public static function renderByUniqueCode(
		string $uniqueCode,
		int $attachedObjectId,
		int $versionId,
		CurrentUser $currentUser,
	): RenderResult
	{
		$file = File::loadByUniqueCode($uniqueCode);
		if (!$file)
		{
			return new RenderResult(UnifiedLinkRenderer::renderAccessDeniedPage(), 403);
		}

		$attachedObject = AttachedObject::loadById($attachedObjectId);
		$version = Version::loadById($versionId);

		return self::render($file, $attachedObject, $version, $currentUser);
	}

	/**
	 * @param int $fileId
	 * @param int $attachedObjectId
	 * @param int $versionId
	 * @param CurrentUser $currentUser
	 * @return RenderResult
	 * @throws NotImplementedException
	 */
	public static function renderByFileId(
		int $fileId,
		int $attachedObjectId,
		int $versionId,
		CurrentUser $currentUser,
	): RenderResult
	{
		$file = File::loadById($fileId)?->getRealObject();
		if (!$file)
		{
			return new RenderResult(UnifiedLinkRenderer::renderAccessDeniedPage(), 403);
		}

		$securityContext = $file->getStorage()?->getSecurityContext($currentUser);

		if (!$securityContext || !$file->canRead($securityContext))
		{
			return new RenderResult(UnifiedLinkRenderer::renderAccessDeniedPage(), 403);
		}

		$attachedObject = AttachedObject::loadById($attachedObjectId);
		$version = Version::loadById($versionId);

		return self::render($file, $attachedObject, $version, $currentUser);
	}

	/**
	 * @param int $attachedObjectId
	 * @param int $versionId
	 * @param CurrentUser $currentUser
	 * @return RenderResult
	 * @throws NotImplementedException
	 * @throws SystemException
	 */
	public static function renderByAttachedObject(
		int $attachedObjectId,
		int $versionId,
		CurrentUser $currentUser,
	): RenderResult
	{
		$attachedObject = AttachedObject::loadById($attachedObjectId);

		if (!$attachedObject?->canRead((int)$currentUser->getId()))
		{
			return new RenderResult(UnifiedLinkRenderer::renderAccessDeniedPage(), 403);
		}

		$file = $attachedObject?->getFile()?->getRealObject();

		if (!$file)
		{
			return new RenderResult(UnifiedLinkRenderer::renderAccessDeniedPage(), 403);
		}

		$version = Version::loadById($versionId);

		return self::render($file, $attachedObject, $version, $currentUser);
	}
}
