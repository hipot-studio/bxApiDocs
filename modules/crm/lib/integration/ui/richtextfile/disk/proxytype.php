<?php

declare(strict_types=1);

namespace Bitrix\Crm\Integration\UI\RichTextFile\Disk;

use Bitrix\Disk\ProxyType\Base;
use Bitrix\Disk\Security\SecurityContext as DiskSecurityContext;

final class ProxyType extends Base
{
	public function getSecurityContextByUser($user): DiskSecurityContext
	{
		return new SecurityContext($user);
	}

	public function getStorageBaseUrl(): string
	{
		return '';
	}

	public function getEntityImageSrc($width, $height): string
	{
		return '/bitrix/js/crm/images/blank.gif';
	}

	public function getTitle(): string
	{
		return 'CRM rich text files';
	}
}
