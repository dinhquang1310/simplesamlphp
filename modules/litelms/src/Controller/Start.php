<?php

declare(strict_types=1);

namespace SimpleSAML\Module\litelms\Controller;

use SimpleSAML\Configuration;
use SimpleSAML\Error;
use SimpleSAML\HTTP\RunnableResponse;
use SimpleSAML\Logger;
use SimpleSAML\Module\litelms\Auth\Source\Ticket;
use SimpleSAML\Session;
use SimpleSAML\Utils;
use Symfony\Component\HttpFoundation\Request;

/** Creates a short-lived, single-use pending context for an LMS ticket. */
class Start
{
    public function __construct(
        protected Configuration $config,
        protected Session $session,
    ) {
    }


    public function start(Request $request): RunnableResponse
    {
        $source = $request->query->get('source');
        $ticket = $request->query->get('ticket');

        if (!is_string($source) || !is_string($ticket) || !Ticket::isValidSource($source) || !Ticket::isValidTicket($ticket)) {
            Logger::warning('LiteLMS SSO start rejected an invalid source or ticket format.');
            throw new Error\BadRequest('Invalid LMS SSO request.');
        }

        $ticketConfig = Ticket::getStartConfiguration();
        $instances = $ticketConfig['instances'];
        if (!is_array($instances) || !isset($instances[$source])) {
            Logger::warning('LiteLMS SSO start rejected an unknown source.');
            throw new Error\BadRequest('Unknown LMS SSO source.');
        }

        $ticketHash = substr(hash('sha256', $ticket), 0, 12);
        $this->session->setData(
            Ticket::PENDING_CONTEXT_TYPE,
            Ticket::PENDING_CONTEXT_ID,
            [
                'source' => $source,
                'ticket' => $ticket,
                'created_at' => time(),
            ],
            $ticketConfig['pending_context_ttl'],
        );

        Logger::info('LiteLMS SSO pending context created for source ' . $source . ' (ticket hash ' . $ticketHash . ').');

        $http = new Utils\HTTP();
        return new RunnableResponse([$http, 'redirectTrustedURL'], [$ticketConfig['bookstack_url']]);
    }
}
