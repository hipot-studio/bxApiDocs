<?php

namespace Bitrix\Sign\Operation\HandOut;

use Bitrix\Main;
use Bitrix\Main\Security\Sign\BadSignatureException;
use Bitrix\Main\Security\Sign\Signer;
use Bitrix\Main\Web\Uri;
use Bitrix\Sign\Contract;
use Bitrix\Sign\Type\HandOut\IssuedFileSubject;

/**
 * The link to a handed-out file, bound to the employee it is issued for.
 *
 * Unlike the link to a signed document, the signature here carries the user: a copy handed out to an
 * employee is theirs and must not open for anybody else who happens to hold the address. The link has
 * no term of its own - the snapshot behind it is immutable and the employee keeps it as long as it
 * exists - so the binding to the user is the only thing standing between the two.
 *
 * Issued only by the surfaces that have checked the right of the current user themselves: the operation
 * signs what it is told to sign and grants nothing on its own.
 */
final class GetIssuedFileUrl implements Contract\Operation
{
	private const AJAX_PATH = '/bitrix/services/main/ajax.php';
	private const ACTION = 'sign.api_v1.Document.IssuedFile.download';

	/** Between the parts of the signed string; absent from every value of `IssuedFileSubject`. */
	private const PAYLOAD_SEPARATOR = '|';

	/**
	 * The salt of the handed-out branch, deliberately apart from `GetSignedB2eFileUrl::B2eFileSalt`.
	 * That signature carries no user at all, so one salt shared between the branches would let a link
	 * of the signed branch open a copy handed out to somebody else.
	 */
	public const IssuedFileSalt = 'signHandOutIssuedFileSalt742';

	public function __construct(
		private readonly IssuedFileSubject $subject,
		private readonly int $subjectId,
		private readonly int $userId,
	)
	{
	}

	/**
	 * @return Main\Result data: `url` - the signed address of the download
	 */
	public function launch(): Main\Result
	{
		$result = new Main\Result();
		if ($this->subjectId < 1 || $this->userId < 1)
		{
			return $result->addError(new Main\Error('Issued file link needs a subject and a user'));
		}

		$uri = new Uri(self::AJAX_PATH);
		$uri->addParams([
			'action' => self::ACTION,
			'subject' => $this->subject->value,
			'subjectId' => $this->subjectId,
			'sign' => (new Signer())->sign(
				self::makePayload($this->subject, $this->subjectId, $this->userId),
				self::IssuedFileSalt,
			),
		]);

		return $result->setData(['url' => $uri->getUri()]);
	}

	/**
	 * Whether the signature was issued for exactly this subject and this user. A signature of another
	 * user, of another subject or of the other branch of links all answer alike: no.
	 */
	public static function verify(
		string $sign,
		IssuedFileSubject $subject,
		int $subjectId,
		int $userId,
	): bool
	{
		if ($sign === '' || $subjectId < 1 || $userId < 1)
		{
			return false;
		}

		try
		{
			$unsigned = (new Signer())->unsign($sign, self::IssuedFileSalt);
		}
		catch (BadSignatureException)
		{
			return false;
		}

		return $unsigned === self::makePayload($subject, $subjectId, $userId);
	}

	/**
	 * The form of the signed string is fixed by the contract of the surface (API-05). The parts are kept
	 * apart by a character no value of a subject carries, so one string is read back as exactly one
	 * triple: run together, a pair like `(1, 12)` and `(11, 2)` would sign the same string and a link of
	 * one employee would open for another. The download point still asks the subject whether the current
	 * user belongs to it - the signature says the link was issued, the subject says it is still theirs.
	 */
	private static function makePayload(IssuedFileSubject $subject, int $subjectId, int $userId): string
	{
		return implode(self::PAYLOAD_SEPARATOR, [$subject->value, $subjectId, $userId]);
	}
}
