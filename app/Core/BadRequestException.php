<?php

/**
 * A request no real form can produce (an array where a string belongs, text in an id field).
 * Router::dispatch answers it with 400, so a tampered request never reaches a TypeError (500).
 */
final class BadRequestException extends RuntimeException
{
}
