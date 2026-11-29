<?php

declare(strict_types=1);

namespace Bitrix\Sign\Rest\V3\Dto\B2e;

use Bitrix\Rest\V3\Attribute\ElementType;
use Bitrix\Rest\V3\Attribute\Title;
use Bitrix\Rest\V3\Dto\Dto;
use Bitrix\Rest\V3\Dto\DtoCollection;
use Bitrix\Sign\Item\Api\Rest\SignDocument\SignDocumentMember;
use Bitrix\Sign\Item\Api\Rest\SignDocument\SignDocumentResponse;
use Bitrix\Sign\Item\Api\Rest\SignDocument\SignDocumentState;
use Bitrix\Sign\Item\Api\Rest\SignDocument\SignMemberData;
use Bitrix\Sign\Item\Api\Rest\SignDocument\SignMemberState;

/**
 * A document sent by sign.b2e.template.send: the same shape sign.b2e.document.get answers for it,
 * so a client reads the answer of the send and of every later poll with one parser.
 */
final class SentDocumentDto extends Dto
{
	#[Title('Document identifier to pass to sign.b2e.document.get')]
	public string $uid;

	#[Title('Document state')]
	public SentDocumentStateDto $state;

	/** @var DtoCollection<SentDocumentMemberDto> */
	#[Title('Document members')]
	#[ElementType(SentDocumentMemberDto::class)]
	public DtoCollection $members;

	/**
	 * @throws \TypeError when the response lacks a value the contract requires
	 */
	public static function fromSignDocumentResponse(SignDocumentResponse $response): self
	{
		$document = new self();
		$document->uid = $response->uid;
		$document->state = self::createState($response->state);
		$document->members = new DtoCollection(SentDocumentMemberDto::class);

		foreach ($response->members as $member)
		{
			$document->members->add(self::createMember($member));
		}

		return $document;
	}

	/**
	 * The answer of a send whose document could not be read back: the uid to poll and the state the send
	 * left the document in.
	 */
	public static function withoutMembers(string $uid, SignDocumentState $state): self
	{
		$document = new self();
		$document->uid = $uid;
		$document->state = self::createState($state);
		$document->members = new DtoCollection(SentDocumentMemberDto::class);

		return $document;
	}

	private static function createMember(SignDocumentMember $source): SentDocumentMemberDto
	{
		$member = new SentDocumentMemberDto();
		$member->uid = $source->uid;
		$member->role = $source->role;
		$member->party = $source->party;
		$member->user = self::createUser($source->user);
		$member->state = self::createState($source->state);

		return $member;
	}

	private static function createUser(SignMemberData $source): SentDocumentMemberUserDto
	{
		$user = new SentDocumentMemberUserDto();
		$user->employeeCode = $source->employeeCode;
		$user->employeeId = $source->employeeId;
		$user->userId = $source->userId;

		return $user;
	}

	private static function createState(SignDocumentState|SignMemberState $source): SentDocumentStateDto
	{
		$state = new SentDocumentStateDto();
		$state->code = $source->code;
		$state->name = $source->name;

		return $state;
	}
}
