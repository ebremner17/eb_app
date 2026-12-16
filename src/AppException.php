<?php

namespace Drupal\eb_app;

/**
 * A failure whose message is safe and useful to show the person.
 */
class AppException extends \RuntimeException {

  public function __construct(string $message, protected int $status = 400) {
    parent::__construct($message);
  }

  public function getStatus(): int {
    return $this->status;
  }

}
