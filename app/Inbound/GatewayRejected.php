<?php

namespace App\Inbound;

use RuntimeException;

/**
 * The remote side refused the request before accepting it. Safe to send again later.
 */
final class GatewayRejected extends RuntimeException {}
