<?php

namespace App\Services\Transactions;

use RuntimeException;

/** A transaction action that isn't allowed right now — the message is shown to staff. */
class TransactionException extends RuntimeException
{
}
