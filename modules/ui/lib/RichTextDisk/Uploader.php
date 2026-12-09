<?php

declare(strict_types=1);

namespace Bitrix\UI\RichTextDisk;

use Bitrix\Main\Loader;
use Bitrix\UI\RichText\Disk\UploaderController;

if (!Loader::includeModule('disk'))
{
	return;
}

final class Uploader extends UploaderController
{
}
