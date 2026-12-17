<?php

declare(strict_types=1);

namespace App\Identity\Application\Command;

use App\Identity\Application\Port\NewTotpSecret;
use App\Identity\Application\Port\TotpSecrets;
use App\Identity\Domain\Exception\TwoFactorFailed;
use App\Identity\Domain\Model\TwoFactor;
use App\Identity\Domain\Model\TwoFactorId;
use App\Identity\Domain\Model\UserId;
use App\Identity\Domain\Repository\TwoFactorRepository;
use App\Identity\Domain\Repository\UserRepository;

final readonly class BeginTwoFactorEnrolmentHandler
{
    public function __construct(
        private UserRepository $users,
        private TwoFactorRepository $twoFactors,
        private TotpSecrets $secrets,
    ) {}

    /**
     * @throws TwoFactorFailed
     */
    public function __invoke(BeginTwoFactorEnrolment $command): NewTotpSecret
    {
        $user = $this->users->get(UserId::fromString($command->userId));

        $existing = $this->twoFactors->findForUser($user->id());

        if ($existing instanceof TwoFactor) {
            // Changing phones goes through disabling first, which costs a code
            // or a recovery code. Letting enrolment quietly replace a confirmed
            // secret would mean anyone holding a live session could swap the
            // second factor for one of their own and keep the account.
            if ($existing->isConfirmed()) {
                throw TwoFactorFailed::alreadyConfirmed();
            }

            // An unconfirmed one is a scan that went nowhere. It proves
            // nothing, so it is replaced rather than kept.
            $this->twoFactors->remove($existing);
        }

        $secret = $this->secrets->create($user->email());

        $this->twoFactors->save(TwoFactor::startEnrolment(
            TwoFactorId::generate(),
            $user->id(),
            $secret->sealed,
        ));

        // Returned, never stored: this is the only moment the plaintext secret
        // is visible, and the only chance to put it in front of a camera.
        return $secret;
    }
}
