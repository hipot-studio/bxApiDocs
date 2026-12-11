<?php

declare(strict_types=1);

namespace Bitrix\Mobile\Internal\Command\Marketing;

use Bitrix\Main\Error;
use Bitrix\Main\Result;
use Bitrix\Mobile\Internal\Entity\Marketing\Banner\BannerDefinition;
use Bitrix\Mobile\Internal\Service\Marketing\Banner\AbstractBannerCodeHandler;
use Bitrix\Mobile\Internal\Service\Marketing\Banner\MarkBannerShownHandler;

/**
 * Counts a showing of a banner to the user within the period of its campaign; a banner without a limit is
 * not counted. The answer is the day of the portal and the moment the next one starts.
 */
final class MarkBannerShownCommand extends AbstractBannerCommand
{
	public const ERROR_INVALID_IMPRESSION_ID = 'MARKETING_IMPRESSION_ID_INVALID';

	private const IMPRESSION_ID_PATTERN = '/^[a-zA-Z0-9-]{1,64}$/D';

	private readonly MarkBannerShownHandler $handler;

	public function __construct(
		int $userId,
		string $code,
		?MarkBannerShownHandler $handler = null,
		public readonly ?string $impressionId = null,
	)
	{
		parent::__construct($userId, $code);

		$this->handler = $handler ?? new MarkBannerShownHandler();
	}

	protected function getHandler(): AbstractBannerCodeHandler
	{
		return $this->handler;
	}

	/**
	 * A malformed showing ID comes from a foreign client and not from a failed write, so it is turned away
	 * before the handler and nothing is logged.
	 */
	protected function refuse(BannerDefinition $banner): ?Error
	{
		if ($this->impressionId === null || preg_match(self::IMPRESSION_ID_PATTERN, $this->impressionId))
		{
			return null;
		}

		return new Error('The showing identifier is malformed.', self::ERROR_INVALID_IMPRESSION_ID);
	}

	protected function execute(): Result
	{
		return ($this->handler)($this);
	}
}
