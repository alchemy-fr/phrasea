<?php

namespace Alchemy\MessengerBundle\Message;

/**
 * The handlers of the message receive the name of the transport it was received on, as their
 * "transportName" argument: "sync" when it is handled in the process that dispatched it
 * (it cannot be redelivered later), null when no transport delivered it.
 */
interface ReceivedTransportSupportInterface
{
}
