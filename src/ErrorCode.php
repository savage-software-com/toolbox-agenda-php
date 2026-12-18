<?php

declare(strict_types=1);

namespace SavageSoftware\ToolboxAgenda;

/**
 * The codes of the API's errors (ApiException::$errorCode): every value of
 * the contract's Problem.error.
 */
enum ErrorCode: string
{
    /** No key, or one that is wrong or revoked (401). */
    case BAD_KEY = 'bad_key';
    /** A public key used from a site not on the team's list (403). */
    case ORIGIN = 'origin';
    /** A secret key sent from a browser (403). Revoke it. */
    case SECRET_IN_BROWSER = 'secret_in_browser';
    /** The team takes no appointments (403). */
    case OFF = 'off';
    /** The team's access to Agenda has ended (403). */
    case ENDED = 'ended';
    /** Too many requests (429); see ApiException::$retryAfter. */
    case TOO_MANY = 'too_many';
    /** Agenda did not understand the request (400). */
    case BAD_JSON = 'bad_json';
    /** ApiException::$fields says per field what is wrong (422). */
    case INVALID = 'invalid';
    /** No such service, person or appointment (404). */
    case NOT_FOUND = 'not_found';
    /** The time was just booked (409); ApiException::$next holds the next free times. */
    case TAKEN = 'taken';
    /** Too late to move or cancel online (409): the message says until when, and whom to call. */
    case TOO_LATE = 'too_late';
    /** The appointment is already cancelled (409). */
    case CANCELLED = 'cancelled';
    /** Agenda could not do it now (500); the message holds a request ID. */
    case FAILED = 'failed';
}
