<?php

declare(strict_types=1);

namespace Bitrix\Disk\Document\Vibeoffice\Open;

use Bitrix\Disk\Document\Models\DocumentSession;
use Bitrix\Disk\Document\Vibeoffice\Logging\DiagnosticContext;

final class OpenAnswer
{
	private function __construct(
		public readonly OpenOutcome $outcome,
		public readonly OpenOperationToken $token,
		public readonly ?OpenDecision $decision = null,
		public readonly ?DocumentSession $session = null,
		private readonly ?array $openConfig = null,
		private readonly ?string $html = null,
		private readonly ?array $editorOptions = null,
	)
	{
		if ($decision !== null && $decision->outcome !== $outcome)
		{
			throw new \InvalidArgumentException('The open decision does not match the answer.');
		}
	}

	public static function ready(array $openConfig, DocumentSession $session, OpenOperationToken $token, ?array $editorOptions = null): self
	{
		return new self(OpenOutcome::Ready, $token, session: $session, openConfig: $openConfig, editorOptions: $editorOptions);
	}

	public static function wait(OpenDecision $decision, OpenOperationToken $token): self
	{
		return new self(OpenOutcome::Wait, $token->withWait($decision->reason), $decision);
	}

	public static function view(
		?array $openConfig,
		DocumentSession $session,
		OpenDecision $decision,
		OpenOperationToken $token,
		?array $editorOptions = null,
	): self
	{
		return new self(OpenOutcome::View, $token, $decision, $session, $openConfig, editorOptions: $editorOptions);
	}

	public static function stub(OpenDecision $decision, string $html, OpenOperationToken $token): self
	{
		if ($decision->stubKind === null)
		{
			throw new \InvalidArgumentException('An open stub requires a stub kind.');
		}

		return new self(OpenOutcome::Stub, $token, $decision, html: $html);
	}

	public function withDeferredRecord(): self
	{
		return new self($this->outcome, $this->token->withDeferredRecord(), $this->decision, $this->session,
			$this->openConfig, $this->html, $this->editorOptions);
	}

	public function editorMode(): ?string
	{
		return match ($this->outcome)
		{
			OpenOutcome::Ready => DiagnosticContext::sessionMode($this->session),
			OpenOutcome::View => 'view',
			default => null,
		};
	}

	public function viewKind(): ?string
	{
		if ($this->outcome !== OpenOutcome::View)
		{
			return null;
		}

		return $this->decision->viewPermanent ? 'permanent' : 'temporary';
	}

	public function toArray(): array
	{
		$data = [
			'outcome' => $this->outcome->value,
			'reason' => $this->decision?->reason->value,
			'traceId' => $this->token->traceId(),
			'operationToken' => $this->token->sign(),
		];

		return $data + match ($this->outcome)
		{
			OpenOutcome::Wait => ['retryAfterMs' => $this->decision->retryAfterMs],
			OpenOutcome::Ready, OpenOutcome::View => [
				'openConfig' => $this->openConfig,
				'documentSession' => [
					'id' => (int)$this->session->getId(),
					'hash' => $this->session->getExternalHash(),
				],
				'editorMode' => $this->editorMode(),
			] + ($this->outcome === OpenOutcome::View ? ['viewKind' => $this->viewKind()] : [])
				+ ($this->editorOptions !== null ? ['editorOptions' => $this->editorOptions] : []),
			OpenOutcome::Stub => ['stubKind' => $this->decision->stubKind->value, 'html' => $this->html],
		};
	}
}
