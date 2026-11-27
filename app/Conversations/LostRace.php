<?php

namespace App\Conversations;

use RuntimeException;

/** Internal: another worker created the same contact first; roll back ours. */
final class LostRace extends RuntimeException {}
