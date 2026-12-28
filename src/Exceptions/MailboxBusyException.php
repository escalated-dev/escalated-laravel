<?php

namespace Escalated\Laravel\Exceptions;

/** Another run is still polling the mailbox. */
class MailboxBusyException extends \RuntimeException {}
