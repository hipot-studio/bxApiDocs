<?php

namespace Bitrix\Sign\Service\Sign\Protocol;

use Bitrix\Main\Type\DateTime;
use Bitrix\Sign\Item;
use Bitrix\Sign\Item\Protocol\MemberRequisites;
use Bitrix\Sign\Item\Protocol\MemberSignatureInfo;
use Bitrix\Sign\Item\Protocol\ProtocolCursor;
use Bitrix\Sign\Item\Protocol\ProtocolHeader;
use Bitrix\Sign\Item\Protocol\ProtocolPage;
use Bitrix\Sign\Item\Protocol\ProtocolReadOptions;
use Bitrix\Sign\Item\Protocol\ProtocolRow;
use Bitrix\Sign\Repository\MemberRepository;
use Bitrix\Sign\Repository\UserRepository;
use Bitrix\Sign\Service\Integration\Crm\MyCompanyService;
use Bitrix\Sign\Service\Sign\MemberService;
use Bitrix\Sign\Service\UserService;
use Bitrix\Sign\Type\DocumentStatus;
use Bitrix\Sign\Type\Member\Role;
use Bitrix\Sign\Type\MemberStatus;
use Bitrix\Sign\Type\Protocol\ProtocolStage;
use Bitrix\Sign\Type\Protocol\SignatureKind;

/**
 * Builds one page of the signing protocol for wave 1 (ALG-03).
 *
 * Rows are assignee + signers only. Requisites come from the safe; names/positions from live profiles.
 */
final class ProtocolReadService
{
	private const STATE_DONE = 'done';
	private const STATE_AWAITING = 'awaiting';
	private const STATE_ATTENTION = 'attention';

	/** Roles the protocol shows, in the order of their stages. */
	private const ROLES = [Role::ASSIGNEE, Role::SIGNER];

	public function __construct(
		private readonly MemberRepository $memberRepository,
		private readonly SignatureInfoProvider $signatureInfoProvider,
		private readonly UserService $userService,
		private readonly MemberService $memberService,
		private readonly MyCompanyService $myCompanyService,
		private readonly UserRepository $userRepository,
	)
	{
	}

	public function getByDocument(Item\Document $document, ProtocolReadOptions $options): ProtocolPage
	{
		$documentId = (int)$document->id;
		$counts = $this->memberRepository->countByDocumentIdGroupedByRoleAndStatus($documentId, ...self::ROLES);

		$signatureDataAvailable = true;
		$rows = [];
		$nextCursor = null;

		if ($options->includeRows)
		{
			$limit = $options->getNormalizedLimit();
			// one member past the page tells whether another page follows
			$members = $this->readMembers($documentId, $counts, $options, $limit + 1);
			$pageMembers = array_slice($members, 0, $limit);

			$memberUids = [];
			$userIds = [];
			foreach ($pageMembers as $index => $member)
			{
				if (is_string($member->uid) && $member->uid !== '')
				{
					$memberUids[] = $member->uid;
				}
				$userIds[$index] = $this->memberService->getUserIdForMember($member, $document);
			}

			$snapshots = $this->signatureInfoProvider->getByMemberUids(
				(string)$document->uid,
				$memberUids,
				$options->signatureDataDeadline,
			);
			$signatureDataAvailable = $snapshots->isSourceAvailable();

			$users = $this->userRepository->listProfilesByIds(array_values(array_unique(array_filter($userIds))));

			foreach ($pageMembers as $index => $member)
			{
				$snap = is_string($member->uid) ? $snapshots->getByMemberUid($member->uid) : null;
				$userId = $userIds[$index];
				$rows[] = $this->makeRow(
					$document,
					$member,
					$snap,
					$signatureDataAvailable,
					$options,
					$userId,
					$userId !== null ? $users->getByIdMap($userId) : null,
				);
			}

			if (count($members) > $limit)
			{
				$last = $pageMembers[array_key_last($pageMembers)];
				$nextCursor = ProtocolCursor::fromMember($last)->encode();
			}
		}

		$header = $this->makeHeader($document, $counts, $signatureDataAvailable);

		return new ProtocolPage($header, $rows, $nextCursor);
	}

	/**
	 * Reads the members of the page stage by stage, each stage in the order of member ids. A numbered page spends
	 * its offset on the stages it passes by their counts and asks the database to skip only the rest of it.
	 *
	 * @param array<string, array<string, int>> $counts
	 * @return list<Item\Member>
	 */
	private function readMembers(int $documentId, array $counts, ProtocolReadOptions $options, int $wanted): array
	{
		$byOffset = $options->isPageAddressedByOffset();
		$skip = $byOffset ? $options->getNormalizedOffset() : 0;
		$position = $byOffset ? null : $this->resolvePosition($documentId, $options->cursor);

		$members = [];
		foreach (self::ROLES as $role)
		{
			$stage = ProtocolStage::byMemberRole($role);
			if ($position !== null && $stage < $position->stage)
			{
				continue;
			}

			$roleTotal = array_sum($counts[$role] ?? []);
			if ($skip >= $roleTotal)
			{
				$skip -= $roleTotal;

				continue;
			}

			$afterId = $position !== null && $stage === $position->stage ? $position->memberId : 0;
			$read = $this->memberRepository->listProtocolMembersByDocumentIdAndRole(
				$documentId,
				$role,
				$afterId,
				$wanted - count($members),
				$skip,
			);
			$members = [...$members, ...$read->toArray()];
			$skip = 0;

			if (count($members) >= $wanted)
			{
				break;
			}
		}

		return $members;
	}

	/**
	 * The position the cursor names, with the stage the member really stands in. A cursor naming a member who is
	 * no longer in the protocol of the document is read as the beginning, so the walk moves on instead of failing.
	 */
	private function resolvePosition(int $documentId, ?ProtocolCursor $cursor): ?ProtocolCursor
	{
		if ($cursor === null)
		{
			return null;
		}

		$role = $this->memberRepository->getRoleOfDocumentMember($documentId, $cursor->memberId, ...self::ROLES);

		return $role !== null
			? new ProtocolCursor(stage: ProtocolStage::byMemberRole($role), memberId: $cursor->memberId)
			: null
		;
	}

	/**
	 * @param array<string, array<string, int>> $counts role => status => count
	 */
	private function makeHeader(
		Item\Document $document,
		array $counts,
		bool $signatureDataAvailable,
	): ProtocolHeader
	{
		$membersTotal = 0;
		$signersTotal = 0;
		$signedCount = 0;
		$states = [
			self::STATE_DONE => 0,
			self::STATE_AWAITING => 0,
			self::STATE_ATTENTION => 0,
		];
		foreach ($counts as $role => $byStatus)
		{
			foreach ($byStatus as $status => $count)
			{
				$membersTotal += $count;
				$states[$this->stateOf((string)$status)] += $count;

				if ($role !== Role::SIGNER)
				{
					continue;
				}

				$signersTotal += $count;
				if ($status === MemberStatus::DONE)
				{
					$signedCount += $count;
				}
			}
		}

		$isFinal = in_array(
			$document->status,
			[DocumentStatus::DONE, DocumentStatus::STOPPED],
			true,
		);

		$completedAt = null;
		if ($isFinal && $document->dateStatusChanged instanceof DateTime)
		{
			$completedAt = gmdate('c', $document->dateStatusChanged->getTimestamp());
		}

		$stoppedBy = $document->status === DocumentStatus::STOPPED
			? ['userName' => $this->resolveStopperName($document), 'stoppedAt' => $completedAt]
			: null
		;

		$companyId = (int)($document->companyEntityId ?? 0);
		$companyName = $companyId > 0
			? $this->myCompanyService->getCompanyName($companyId)
			: null
		;

		return new ProtocolHeader(
			documentTitle: (string)($document->title ?? ''),
			status: (string)($document->status ?? ''),
			signedCount: $signedCount,
			signersTotal: $signersTotal,
			approvedCount: 0,
			reviewersTotal: 0,
			filledCount: 0,
			editorsTotal: 0,
			completedAt: $completedAt,
			stoppedBy: $stoppedBy,
			documentNumber: (string)($document->externalId ?? ''),
			processId: (string)($document->groupId ?? $document->id ?? ''),
			isFinal: $isFinal,
			membersTotal: $membersTotal,
			signatureDataAvailable: $signatureDataAvailable,
			companyName: $companyName !== '' ? $companyName : null,
			stateDoneCount: $states[self::STATE_DONE],
			stateAwaitingCount: $states[self::STATE_AWAITING],
			stateAttentionCount: $states[self::STATE_ATTENTION],
		);
	}

	/**
	 * AC-022: a signing stopped by the service itself, by the term running out or by a failure of the provider
	 * is named by no user, and the head tells the moment alone instead of an empty place where a name stands.
	 */
	private function resolveStopperName(Item\Document $document): ?string
	{
		$userId = (int)($document->stoppedById ?? 0);
		if ($userId <= 0)
		{
			return null;
		}

		$user = $this->userService->getUserById($userId);

		return $user !== null ? $this->userService->getFixedOrderFullName($user) : null;
	}

	/**
	 * ALG-04: what a member counts as in the statistics of the head. The state is taken from the status the row
	 * of the member states, so the statistics and the rows under them never disagree.
	 */
	private function stateOf(string $status): string
	{
		return match (MemberStatus::toPresentedView($status))
		{
			'signed' => self::STATE_DONE,
			'refused', 'stopped' => self::STATE_ATTENTION,
			default => self::STATE_AWAITING,
		};
	}

	private function makeRow(
		Item\Document $document,
		Item\Member $member,
		?MemberSignatureInfo $snap,
		bool $sourceAvailable,
		ProtocolReadOptions $options,
		?int $userId,
		?Item\User $user,
	): ProtocolRow
	{
		$kind = SignatureKind::detect($document->providerCode, $member->role);
		$requisites = $this->readLiveRequisites($member, $userId, $user);

		$cert = null;
		$certState = ProtocolRow::CERT_STATE_NOT_EXPECTED;
		if ($kind->isBackedByCertificate())
		{
			if (!$sourceAvailable)
			{
				$certState = ProtocolRow::CERT_STATE_UNKNOWN;
			}
			elseif ($snap?->certSerial)
			{
				$certState = ProtocolRow::CERT_STATE_PRESENT;
				$cert = [
					'serial' => $snap->certSerial,
					'validFrom' => $snap->certValidFrom ? gmdate('c', $snap->certValidFrom->getTimestamp()) : null,
					'validTo' => $snap->certValidTo ? gmdate('c', $snap->certValidTo->getTimestamp()) : null,
				];
			}
			else
			{
				$certState = ProtocolRow::CERT_STATE_UNKNOWN;
			}
		}

		$procuration = null;
		if ($snap?->procNumber)
		{
			$procuration = [
				'number' => $snap->procNumber,
				'dateStart' => $snap->procDateStart,
				'dateEnd' => $snap->procDateEnd,
			];
		}

		$avatarUrl = $options->includeAvatars && $user !== null
			? $this->userService->getUserAvatar($user)
			: null
		;

		return new ProtocolRow(
			memberId: (int)$member->id,
			role: $member->role,
			rowStatus: MemberStatus::toPresentedView((string)$member->status) ?: (string)$member->status,
			actedAt: $this->resolveActedAt($member),
			actedAtSource: 'member',
			name: $requisites->name,
			position: $requisites->position,
			department: $requisites->department,
			requisitesSource: MemberRequisites::SOURCE_PROFILE,
			signatureKind: $kind === SignatureKind::NONE ? null : $kind->getLabel(),
			provider: $document->providerCode,
			cert: $cert,
			procuration: $procuration,
			avatarUrl: $avatarUrl,
			certState: $certState,
		);
	}

	/**
	 * A refusal leaves the date of the signature empty and is dated by the change of the status. A member who has
	 * neither signed nor refused has not acted yet.
	 */
	private function resolveActedAt(Item\Member $member): ?string
	{
		$moment = match ($member->status)
		{
			MemberStatus::DONE => $member->dateSigned,
			MemberStatus::REFUSED => $member->dateStatusChanged,
			default => null,
		};

		return $moment instanceof DateTime ? gmdate('c', $moment->getTimestamp()) : null;
	}

	private function readLiveRequisites(Item\Member $member, ?int $userId, ?Item\User $user): MemberRequisites
	{
		if ($userId === null)
		{
			return new MemberRequisites(
				name: $member->name,
				position: null,
				department: null,
				source: MemberRequisites::SOURCE_ENTITY,
			);
		}

		if ($user === null)
		{
			return new MemberRequisites(
				name: $member->name,
				position: null,
				department: null,
				source: MemberRequisites::SOURCE_PROFILE,
			);
		}

		return new MemberRequisites(
			name: $this->userService->getFixedOrderFullName($user),
			position: $user->workPosition,
			department: null,
			source: MemberRequisites::SOURCE_PROFILE,
		);
	}
}
