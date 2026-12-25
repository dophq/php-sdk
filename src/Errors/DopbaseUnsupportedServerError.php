<?php

declare(strict_types=1);

namespace Dopbase\Errors;

/** The server has no `/api/v1/runtime/secrets` route, so it's older than this SDK supports. */
class DopbaseUnsupportedServerError extends DopbaseError {}
