<?php

namespace App\Domain\Mail;

use RuntimeException;

/** Why an email was not read, in words for the people on the trip. */
final class CannotRead extends RuntimeException {}
