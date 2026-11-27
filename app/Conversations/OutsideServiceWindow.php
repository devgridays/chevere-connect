<?php

namespace App\Conversations;

use RuntimeException;

/** Free-form text is only allowed within 24 hours of the person's last message. */
class OutsideServiceWindow extends RuntimeException {}
