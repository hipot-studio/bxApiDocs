<?php
declare(strict_types=1);

namespace Bitrix\Disk\Internal\Service\OnlyOffice\Save;

use Bitrix\Disk\Document\Models\DocumentSession;

/**
 * The state of the session for a page which may have missed the message of the channel about it.
 *
 * The report has the shape of that message, so the page handles both alike. The failure category lives
 * only in the result of the writing, so a reading has none and the page tells a refusal by the status.
 * Nothing is written here: a page asking about a document must not keep its session looking alive.
 */
final class SessionStateReader
{
	/**
	 * @return array{report: array|null, contentStatus: int}|null null when the key has no info row.
	 */
	public function read(DocumentSession $session): ?array
	{
		$info = $session->getInfo();
		if (!$info)
		{
			return null;
		}

		return [
			'report' => (new SessionReportBuilder())->buildSessionEndReport($session, $info, $info->wasFinallySaved()),
			'contentStatus' => $info->getContentStatus(),
		];
	}
}
