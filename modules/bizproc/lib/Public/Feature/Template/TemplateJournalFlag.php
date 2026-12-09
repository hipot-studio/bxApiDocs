<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Public\Feature\Template;

use Bitrix\Main\Config\Feature\AbstractFlag;

/**
 * The internal page of the journal of a template. Off by default: the page is for our own portals and is
 * never turned on for clients.
 */
final class TemplateJournalFlag extends AbstractFlag
{
}
