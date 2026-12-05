<?php

declare(strict_types=1);

namespace Infocyph\Omnibus\Broadcasting;

/**
 * Public authorization contract implemented by application hosts.
 *
 * @api
 */
interface ChannelAuthorizer
{
    public function allows(object $principal, Channel $channel): bool;
}
