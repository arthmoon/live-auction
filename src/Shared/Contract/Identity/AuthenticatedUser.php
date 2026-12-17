<?php

declare(strict_types=1);

namespace App\Shared\Contract\Identity;

/**
 * Who is making the request, as far as any context other than Identity is
 * allowed to know.
 *
 * Catalog needs the caller's id to decide whose lot this is. Reaching for
 * Identity's SecurityUser to get it would be one context reaching into
 * another's classes, which deptrac refuses and which would mean that a change
 * to how Identity models a user is a change to Catalog.
 *
 * So the contract lives in Shared and names exactly one thing: an opaque
 * identifier. No email, no roles, no status — those are Identity's business,
 * and anything here that duplicated them would be a second definition of a
 * user waiting to disagree with the first.
 */
interface AuthenticatedUser
{
    /**
     * The uuid of the account, which other contexts hold under their own
     * names: Catalog calls it a SellerId.
     */
    public function id(): string;
}
