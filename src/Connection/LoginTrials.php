<?php

namespace ImapPolyfill\Connection;

/**
 * c-client's SET_MAXLOGINTRIALS, which imap_open() and imap_reopen() set
 * from a nonzero $retries: how many times a refused login is sent again on
 * the same connection. It is a process-wide parameter, not a property of a
 * connection, so a later call that passes 0 inherits whatever was set last
 * (MAXLOGINTRIALS, 3, until then). mail_parameters() with no stream hands it
 * to every driver, which is why IMAP and POP3 share the one value.
 *
 * A connection that fails is never dialled again: the count is of logins.
 */
final class LoginTrials
{
    private static int $limit = 3;

    public static function limitTo(int $trials): void
    {
        self::$limit = $trials;
    }

    /**
     * Sends the login until the server accepts it or the trials run out,
     * the loop of imap_login() (imap4r1.c) and pop3_auth()'s USER/PASS
     * branch (pop3.c). Each trial that fails is logged with what it was
     * answered, "Too many login failures" follows the one that was the
     * last allowed, and the loop goes on only while there is a connection
     * to try on: not after one that broke, whose answer is the text the
     * break is reported with, and not after a server that said BYE.
     *
     * A connection lost before any refusal is not a login refused, and
     * leaves as the failure it is.
     *
     * @param \Closure(): void $login
     * @param (\Closure(): bool)|null $hasServerLeft whether the server announced it is closing
     *
     * @throws LoginRefused
     */
    public static function attempt(#[\SensitiveParameter] \Closure $login, ?\Closure $hasServerLeft = null): void
    {
        $answers = [];

        while (true) {
            try {
                $login();

                return;
            } catch (CommandFailedException $e) {
                $answers[] = $e->getMessage();
                $connected = $hasServerLeft === null || !$hasServerLeft();
            } catch (\RuntimeException $e) {
                if ($answers === []) {
                    throw $e;
                }

                $answers[] = $e->getMessage();
                $connected = false;
            }

            $exhausted = count($answers) >= self::$limit;

            if ($exhausted || !$connected) {
                throw new LoginRefused($answers, $exhausted);
            }
        }
    }
}
