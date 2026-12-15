<?php

namespace App\Services;

use RuntimeException;

/** The gateway could not be reached or answered something unusable. The message is ours and never carries a response body or a key. */
class MidtransException extends RuntimeException {}
