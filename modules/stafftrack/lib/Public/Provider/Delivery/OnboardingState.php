<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Public\Provider\Delivery;

final readonly class OnboardingState
{
	public function __construct(
		public bool $intro,
		public bool $introSetup,
		public bool $wizard,
		public bool $distributeAha,
		public bool $issueAha,
		public bool $marksAha,
		public bool $printAha = false,
		public ?bool $basesAha = null,
	)
	{
	}

	public static function none(): self
	{
		return new self(false, false, false, false, false, false);
	}

	/**
	 * @return array{
	 *     intro: bool,
	 *     introSetup: bool,
	 *     wizard: bool,
	 *     aha: array{distribute: bool, issue: bool, print: bool, marks: bool, bases?: bool},
	 * }
	 */
	public function toArray(): array
	{
		$aha = [
			'distribute' => $this->distributeAha,
			'issue' => $this->issueAha,
			'print' => $this->printAha,
			'marks' => $this->marksAha,
		];
		if ($this->basesAha !== null)
		{
			$aha['bases'] = $this->basesAha;
		}

		return [
			'intro' => $this->intro,
			'introSetup' => $this->introSetup,
			'wizard' => $this->wizard,
			'aha' => $aha,
		];
	}
}
