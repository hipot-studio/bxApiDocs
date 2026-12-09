<?php

declare(strict_types=1);

namespace Bitrix\Vibecodeconnector\Internal\Service\Catalog\Identity;

use Bitrix\Main\ArgumentException;
use Bitrix\Vibecodeconnector\Internal\Repository\Pairing\PairingRepository;
use Bitrix\Vibecodeconnector\Internal\Service\Auth\CloudSharedVerifier;

/**
 * Guards that a pairing issuer stamped on a catalog item is a known VibeCode server.
 *
 * An issuer is known when a pairing row is stored for it or, on a cloud portal, when the cloud-shared
 * slot applies to it - the same rule the incoming JWT check uses, since cloud portals have no pairing row.
 *
 * Shared by the create path and the pairing bind path so both reject an unknown issuer identically.
 */
final class KnownPairingIss
{
	public function __construct(
		private readonly PairingRepository $pairingRepository = new PairingRepository(),
		private readonly CloudSharedVerifier $cloudSharedVerifier = new CloudSharedVerifier(),
	) {}

	/**
	 * @throws ArgumentException when no pairing row is stored for the issuer and the cloud slot does not apply.
	 */
	public function assert(string $iss): void
	{
		if (
			$this->pairingRepository->findByIss($iss) === null
			&& !$this->cloudSharedVerifier->isApplicable($iss)
		)
		{
			throw new ArgumentException('Unknown pairing iss', 'iss');
		}
	}

	/**
	 * Same check, but the row is always read from the table itself, never from the cache, and where
	 * the driver supports it the row stays locked until the caller's transaction ends - so an
	 * unregistration cannot delete the issuer between the check and the write that relies on it.
	 *
	 * Callers that want the lock must be inside a transaction; without row-locking support the
	 * check still bypasses the cache, which is the part that matters even unsynchronised: a cached
	 * entry can outlive the deletion by a process that could not invalidate it here.
	 *
	 * A cloud issuer has no row, so there is nothing to lock: it is accepted by the cloud slot,
	 * which no unregistration can withdraw.
	 *
	 * @throws ArgumentException when no pairing row is stored for the issuer and the cloud slot does not apply.
	 */
	public function assertLocked(string $iss): void
	{
		if (
			!$this->pairingRepository->lockByIss($iss)
			&& !$this->cloudSharedVerifier->isApplicable($iss)
		)
		{
			throw new ArgumentException('Unknown pairing iss', 'iss');
		}
	}
}
