<?php

namespace App\Inbound;

use RuntimeException;

/**
 * The response never came back. The remote side may or may not have accepted the request.
 */
final class GatewayTimeout extends RuntimeException {}
