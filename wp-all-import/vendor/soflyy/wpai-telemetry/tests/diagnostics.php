<?php

namespace Soflyy\WpaiTelemetry;

// Capture fixed local diagnostics without writing files.
function error_log($message)
{
    \WP::$logs[] = $message;
}
