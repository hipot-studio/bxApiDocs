<?php

namespace Bitrix\Sign\Item\Protocol;

use Bitrix\Sign\Contract;

final class ProtocolRow implements Contract\Item
{
	/** A certificate the row names. */
	public const CERT_STATE_PRESENT = 'present';

	/** No certificate stands behind a signature of this kind, and the row states that. */
	public const CERT_STATE_NOT_EXPECTED = 'not-expected';

	/** A certificate was due, and the source handed over no record of it. */
	public const CERT_STATE_UNKNOWN = 'unknown';

	public function __construct(
		public readonly int $memberId,
		public readonly ?string $role,
		public readonly string $rowStatus,
		public readonly ?string $actedAt,
		public readonly string $actedAtSource,
		public readonly ?string $name,
		public readonly ?string $position,
		public readonly ?string $department,
		/**
		 * Where the three above came from: the snapshot of the moment of the action, or the profile as it is
		 * today. A document signed before the snapshot existed has only the latter.
		 *
		 * @see MemberRequisites
		 */
		public readonly string $requisitesSource,
		public readonly ?string $signatureKind,
		/**
		 * Who carried the signing of this member out. It stands on the row and not in the head of the sheet:
		 * one document can be signed through two providers at once - an employee in one and the head of the
		 * company in another - and a single line above the members would name one of them for everyone.
		 */
		public readonly ?string $provider,
		public readonly ?array $cert,
		public readonly ?array $procuration,
		public readonly ?string $avatarUrl,
		/**
		 * What the certificate column of this row states: a certificate, the absence of one by the kind of the
		 * signature, or a record the source did not hand over. The three read differently to a human, and a
		 * dash for all of them would pass "we do not know" off as "there was none".
		 */
		public readonly string $certState = self::CERT_STATE_NOT_EXPECTED,
	)
	{
	}

	public function toArray(): array
	{
		return [
			'memberId' => $this->memberId,
			'role' => $this->role,
			'rowStatus' => $this->rowStatus,
			'actedAt' => $this->actedAt,
			'actedAtSource' => $this->actedAtSource,
			'name' => $this->name,
			'position' => $this->position,
			'department' => $this->department,
			'requisitesSource' => $this->requisitesSource,
			'signatureKind' => $this->signatureKind,
			'provider' => $this->provider,
			'cert' => $this->cert,
			'certState' => $this->certState,
			'procuration' => $this->procuration,
			'avatarUrl' => $this->avatarUrl,
		];
	}
}
