<?php

namespace Escalated\Laravel\Exceptions;

/** The poll could not keep its hold on the mailbox and stopped before it was done. */
class MailboxLostException extends \RuntimeException {}
