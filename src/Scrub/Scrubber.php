<?php

declare(strict_types=1);

namespace RunResq\Sensor\Scrub;

use RuntimeException;
use Throwable;

/**
 * Client-side PII scrubbing. Over-redaction is recoverable and
 * under-redaction is not, so every rule errs toward redacting.
 *
 * - A key matching `password`, `passwd`, `passphrase`, `token`, `secret`, `api_key`, `private_key` or `access_key`, or
 *   holding the word `pwd`, `cvv`, `cvc` or a card number's name, has its whole value redacted, whatever the value is. A
 *   nested name counts with its parent's (`card[number]`, `private[key]`), and `credit_card` alone loses its value. So
 *   does an `Authorization`, `Proxy-Authorization`, `Cookie` or `Set-Cookie` header. A key is compared lower-cased with
 *   every non-alphanumeric removed, so `api_key`, `api-key`, `apiKey`, `ApiKey` and the `X-Api-Key` header are one
 *   key, and a substring match redacts `passwordless` too.
 * - In every string: email addresses, Malaysian IC numbers (the separated `\d{6}-\d{2}-\d{4}` AND the bare `\d{12}`),
 *   Malaysian phone numbers (mobile and landline, with or without `+60`, spaces and hyphens), and bearer tokens.
 * Work is bounded so a crafted exception cannot make the scrub the outage: a deadline checked at every node,
 * and caps that truncate before any pattern runs. A failure of any kind (a throw, the deadline, a regex that gives up)
 * redacts the one value it failed on and is counted ({@see self::takeRedacted()}); the event is delivered. The FILE scrub still throws.
 */
class Scrubber
{
    public const REDACTED = '[REDACTED]';

    /** Half of the 50 ms: the rest is for capture and delivery. */
    public const BUDGET_MS = 25;

    /** A value longer than this is cut before scrubbing: 1 KiB holds any field a bug report needs. */
    public const MAX_VALUE_BYTES = 1024;

    /** An exception message gets more room: it is the one free text a report is read for. */
    public const MAX_MESSAGE_BYTES = 8192;

    /** How much of a too long text is read past what is kept, so that a secret lying across the cut is seen whole. */
    public const CUT_MARGIN = 320;

    /** The values that only end at a closing mark (a quoted password, a URL's userinfo), when the text was cut before that mark; each with the characters it cannot be there without. */
    private const OPEN_ENDS = [
        '/(?:password|passwd|pwd|secret|token|api[_-]?key|signature)\w*\s*[=:]\s*\K(?:"[^"\n]*+|\'[^\'\n]*+)\z/i' => '"\'',
        '~://\K[^\s/@]++\z~' => '/',
    ];

    /** Entries kept per array: a form or header set larger than this is not a bug report's context. */
    public const MAX_ENTRIES = 100;

    /** Nesting kept: deeper values are replaced, not walked. */
    public const MAX_DEPTH = 6;

    /** Matched against a key normalised by {@see self::normalised()}: `api_key` is `apikey` there. */
    private const SENSITIVE_KEY = '/password|passwd|passphrase|token|secret|apikey|privatekey|accesskey/';

    /** Short names, matched against whole words of a key ({@see self::words()}), so `discard_number`, `pwned_at` or `cv_version` stay. */
    private const SENSITIVE_WORDS = '/(?<= )(?:pwd\S*|\S*pwd|\S*(?:cvv|cvc)2?|(?:(?:credit|debit) ?)?cards? ?(?:numbers?|num|no)\d*|cc ?(?:number|num|no))(?= )/';

    /** A key that ends as a whole card does (`credit_card`): its own value goes; an array under it is walked, so that `credit_card[type]` stays. */
    private const WHOLE_CARD = '/(?<= )(?:credit|debit) ?cards? $/';

    /** Whole names, also as a server variable spells them (`HTTP_AUTHORIZATION`, `REDIRECT_HTTP_AUTHORIZATION`). */
    private const SENSITIVE_HEADER = '/^(?:redirect|http)*(authorization|proxyauthorization|cookie|setcookie|phpauthuser)$/';

    /** A name that holds both `auth` and `pw`, `pass` or `digest`: the Basic or Digest login PHP hands over (`PHP_AUTH_PW`, `php-auth-digest`, `auth_pass`). */
    private const AUTH_SECRET = '/^(?=.*auth)(?=.*(?:pw|pass|digest))/';

    /**
     * A request HEADER's name that says its value is a credential, on the {@see self::normalised()} name: `php-auth-pw` is the Basic password again, beside `authorization`. Headers only, so that a field named
     * `monkey` or `session_count` stays. Anything that ends in `key` is taken for one. The hub hides by the same names.
     */
    private const CREDENTIAL_HEADER = '/authorization|auth(?:pw|pass|user|digest)|auth$|cookie|token|secret|passw(?:or)?d|passphrase|pwd|key$|credential|assertion|jwt|oidcdata|session|clientcert|clientprincipal|originverify|signature|hmac/';

    private const EMAIL = '/[A-Za-z0-9._%+\-]+@[A-Za-z0-9.\-]+\.[A-Za-z]{2,}/';

    /** Applied in order; each is a pair of pattern and replacement. */
    private const PATTERNS = [
        // The bindings of a Laravel QueryException message: Laravel interpolates them UNQUOTED, so a value cannot be told from SQL and the tail goes, from the first keyword that takes values to the clause's closing
        // bracket. The SQL's shape before it stays. Linear: one lazy run per `SQL:`, and the tail always ends at the line's end.
        '/\bSQL:[^\n]*?\s(?:values|set|where|having|in|like|between)\b\K[^\n]*?(?=\)\s*$|$)/im',
        // A URL's userinfo (`user:pass@` or a bare token before the `@`).
        '~(?<=://)[^\s/@]++(?=@)~',
        // A PostgreSQL constraint detail names the offending value: `Key (email)=(a@b.c) already exists.`
        '/\bKey \([^)\n]{0,200}\)=\(\K(?:[^\n]{0,400}?(?=\) (?:already exists|is (?:not present|still referenced)))|[^\n]*+)/i',
        // The value of anything named like a secret, in a query string, a DSN or a sentence: `access_token=…`, `password: "…"`, `client_secret=…`.
        '/(?:password|passwd|pwd|secret|token|api[_-]?key|signature)\w*\s*[=:]\s*\K(?:"[^"\n]*"|\'[^\'\n]*\'|[^\s&;,)"\']++)/i',
        // The short query-string names a signed or keyed URL uses.
        '/(?<=[?&])(?:key|sig|auth|code|ticket)=\K[^\s&;,)"\']++/i',
        // Password hashes (bcrypt, argon2, pbkdf2, crypt) and JWTs.
        '/\$(?:2[abxy]|argon2id?|argon2d|pbkdf2(?:-\w+)?|[156])\$[A-Za-z0-9.\/$=,+\-]{8,}/',
        '/(?<![A-Za-z0-9_\-])eyJ[A-Za-z0-9_\-]{4,}+\.eyJ[A-Za-z0-9_\-]{4,}+(?:\.[A-Za-z0-9_\-]*+)?/',
        '/\bBearer\s+[A-Za-z0-9._~+\/=-]+/i',
        '/\bBasic\s+[A-Za-z0-9+\/]{8,}={0,2}/i',
        self::EMAIL,
        '/(?<!\d)\d{6}-\d{2}-\d{4}(?!\d)/',
        '/(?<!\d)\d{12}(?!\d)/',
        // Mobile 01x and landline 0[3-9], national or +60; space, hyphen or dot between the groups.
        '/(?<![\w])(?:\+?60|0)[\s.-]?(?:1\d|[3-9])[\s.-]?\d{3,4}[\s.-]?\d{4}(?!\d)/',
        // The same with a bracketed area code: (03) 2123 4567, (012) 345 6789.
        '/(?<![\w])\(0(?:1\d|[3-9])\)[\s.-]?\d{3,4}[\s.-]?\d{4}(?!\d)/',
    ];

    /** The time a whole file gets: a 10 MB log is not an exception message. A scrub past it fails, and the file is not sent. */
    public const FILE_BUDGET_MS = 5000;

    /** A key and its value in free text (`password=hunter2`, `api_key: abc`): the value is redacted, the key stays, for the FILE scrub only. */
    /** A quoted sensitive key with a quoted string value (`"password": "hunter2"`, JSON): the value is redacted, the key and the quotes stay. The key is bounded so each quote is read once. */
    private const FILE_JSON_SECRET = '/("[A-Za-z0-9_.\- ]{0,64}?(?:password|passwd|pwd|token|secret|api[_-]?key|authorization)[A-Za-z0-9_.\- ]{0,64}"\s*:\s*)"[^"\\\\]*+(?:\\\\.[^"\\\\]*+)*+"/i';

    private const FILE_KEY_VALUE = '/\b(password|passwd|pwd|token|secret|api[_-]?key)\b(\s*[=:]\s*)\S+/i';

    /**
     * The patterns for a FILE (up to 10 MB of a reporter's choosing). The event patterns are bounded by their caps (1 KiB, 8 KiB); over a file the email pattern would restart its local-part
     * scan at every character of a long word and take quadratic time (a 10 MB run of `a` is a denial of service on the client's server, and the JIT ignores the backtrack limit). The file form
     * starts only where a run of local-part characters starts (a lookbehind), so each run is read once: the same matches, linear time.
     *
     * @return list<string>
     */
    private static function filePatterns(): array
    {
        return array_map(fn (string $p): string => $p === self::EMAIL ? '/(?<![A-Za-z0-9._%+\-])[A-Za-z0-9._%+\-]+@[A-Za-z0-9.\-]+\.[A-Za-z]{2,}/' : $p, self::PATTERNS);
    }

    private int $deadline = 0;

    /** Values redacted whole because scrubbing them failed (a throw, the deadline, a regex that gave up) since {@see self::takeRedacted()}. */
    private int $redacted = 0;

    /** While true the client's own rules are skipped and only the built-in floor runs (the structural fields). */
    private bool $structural = false;

    /** @var list<PiiRule> */
    private readonly array $rules;

    /** @param  list<PiiRule>  $rules  the client's own rules: they add to the built-ins, never replace one */
    public function __construct(private readonly int $budgetMs = self::BUDGET_MS, array $rules = [])
    {
        $this->rules = $rules;
    }

    /** Any value, scrubbed: arrays keep their shape and keys, strings are cut and redacted. */
    public function scrub(mixed $value): mixed
    {
        $this->start();

        return $this->walk($value, 0);
    }

    /**
     * A request's headers, name => value: scrubbed like any value, and a header that carries a credential loses its value whatever it looks like.
     *
     * @param  array<array-key, mixed>  $headers
     * @return array<array-key, mixed>
     */
    public function scrubHeaders(array $headers): array
    {
        $clean = (array) $this->scrub($headers);
        foreach ($clean as $name => $value) {
            if (self::credentialHeader((string) $name)) {
                $clean[$name] = self::REDACTED;
            }
        }

        return $clean;
    }

    public static function credentialHeader(string $name): bool
    {
        return preg_match(self::CREDENTIAL_HEADER, self::normalised($name)) === 1;
    }

    /**
     * A STRUCTURAL value (a frame's file, line, class and function): the built-in floor only. A client's `value_pattern` rule never applies here, so no rule can
     * change a frame, and with it the fingerprint, or make the scrub throw on it.
     */
    public function scrubStructural(mixed $value): mixed
    {
        $this->structural = true;
        try {
            return $this->scrub($value);
        } finally {
            $this->structural = false;
        }
    }

    /**
     * The message for the FINGERPRINT: the built-in floor only, no client rule, cut like any message. Null when the scrub fails: nothing is counted as redacted
     * (the stored message's own scrub counts that), and the caller sends no basis.
     */
    public function floorText(string $text): ?string
    {
        $this->structural = true;
        try {
            $this->start();

            // Hashed, never sent: cut first as it always was, so an error keeps its group.
            return $this->clean(mb_strcut($text, 0, self::MAX_MESSAGE_BYTES, 'UTF-8'));
        } catch (Throwable) {
            return null;
        } finally {
            $this->structural = false;
        }
    }

    /** The count of values redacted on a failure since the last call, reset to zero. */
    public function takeRedacted(): int
    {
        $count = $this->redacted;
        $this->redacted = 0;

        return $count;
    }

    /** One free-text field (the exception message), at most $maxBytes of it. */
    public function scrubText(string $text, int $maxBytes = self::MAX_MESSAGE_BYTES): string
    {
        $this->start();

        return $this->redactOrMark($text, $maxBytes);
    }

    /**
     * A whole text file: the same patterns as every string, plus `key=value` pairs of the sensitive keys, over the entire text with NO truncation, within
     * {@see self::FILE_BUDGET_MS}. It is text or it fails: invalid UTF-8 or a NUL byte throws, as does the deadline or a pattern the regex engine gives up on; the caller sends nothing.
     */
    public function scrubFile(string $text, ?int $budgetMs = null): string
    {
        if (str_contains($text, "\0") || ! mb_check_encoding($text, 'UTF-8')) {
            throw new RuntimeException('file is not text');
        }
        $this->deadline = hrtime(true) + ($budgetMs ?? self::FILE_BUDGET_MS) * 1_000_000;
        foreach ([...self::filePatterns(), self::FILE_JSON_SECRET, self::FILE_KEY_VALUE] as $pattern) {
            $this->check();
            $replacement = match ($pattern) {
                self::FILE_KEY_VALUE => '$1$2'.self::REDACTED,
                self::FILE_JSON_SECRET => '$1"'.self::REDACTED.'"',
                default => self::REDACTED,
            };
            $replaced = preg_replace($pattern, $replacement, $text);
            if ($replaced === null) {
                throw new RuntimeException('scrub pattern failed: '.preg_last_error_msg());
            }
            $text = $replaced;
        }

        return $this->applyRules($text);
    }

    private function start(): void
    {
        $this->deadline = hrtime(true) + $this->budgetMs * 1_000_000;
    }

    private function check(): void
    {
        if (hrtime(true) > $this->deadline) {
            throw new ScrubTimeout('scrub budget exceeded');
        }
    }

    /** A value whose scrub fails is redacted whole and counted; the event is still delivered. */
    private function redactOrMark(string $text, int $maxBytes): string
    {
        try {
            return $this->redact($text, $maxBytes);
        } catch (Throwable) {
            $this->redacted++;

            return self::REDACTED;
        }
    }

    private function walk(mixed $value, int $depth, ?string $parent = null): mixed
    {
        try {
            $this->check();
        } catch (Throwable) {
            $this->redacted++;

            return self::REDACTED;
        }
        if (is_string($value)) {
            return $this->redactOrMark($value, self::MAX_VALUE_BYTES);
        }
        if (! is_array($value)) {
            return is_scalar($value) || $value === null ? $value : self::REDACTED;
        }
        if ($depth >= self::MAX_DEPTH) {
            return self::REDACTED;
        }

        $out = [];
        $kept = 0;
        foreach ($value as $key => $item) {
            if (++$kept > self::MAX_ENTRIES) {
                break;
            }
            // A list entry goes by the name of the list that holds it.
            $name = is_string($key) ? $key : $parent;
            $out[$key] = $name !== null && $this->hides($name, $parent, $item) ? self::REDACTED : $this->walk($item, $depth + 1, $name);
        }

        return $out;
    }

    /** Is this entry's value redacted, by its own name or by its parent's name and its own together? */
    private function hides(string $name, ?string $parent, mixed $value): bool
    {
        $names = $parent === null || $parent === $name ? [$name] : [$name, $parent.' '.$name];
        foreach ($names as $candidate) {
            if ($this->sensitive($candidate) || (! is_array($value) && preg_match(self::WHOLE_CARD, self::words($candidate)) === 1)) {
                return true;
            }
            // Under a plain `card` only a value that IS a card number goes: a playing card or a card's id stays.
            if (str_ends_with(self::words($candidate), ' card ') && (is_string($value) || is_int($value)) && self::cardNumber((string) $value)) {
                return true;
            }
        }

        return false;
    }

    /** 13 to 19 digits, spaces or dashes between them allowed, that pass the Luhn check every card number passes. */
    private static function cardNumber(string $value): bool
    {
        $digits = str_replace([' ', '-'], '', trim($value));
        if (preg_match('/^\d{13,19}$/D', $digits) !== 1) {
            return false;
        }
        $sum = 0;
        foreach (str_split(strrev($digits)) as $i => $digit) {
            $n = (int) $digit * ($i % 2 === 1 ? 2 : 1);
            $sum += $n > 9 ? $n - 9 : $n;
        }

        return $sum % 10 === 0;
    }

    private function sensitive(string $name): bool
    {
        $key = self::normalised($name);
        foreach ($this->rules as $rule) {
            if ($rule->kind === 'field_name' && str_contains($key, $rule->fragment())) {
                return true;
            }
        }

        return preg_match(self::SENSITIVE_KEY, $key) === 1 || preg_match(self::SENSITIVE_HEADER, $key) === 1 || preg_match(self::AUTH_SECRET, $key) === 1 || preg_match(self::SENSITIVE_WORDS, self::words($name)) === 1;
    }

    /** A key's words, lower-cased and each between spaces: `userPwd`, `user_pwd` and `user-pwd` are all ` user pwd `. */
    private static function words(string $key): string
    {
        return ' '.strtolower(trim((string) preg_replace(['/([a-z0-9])([A-Z])/', '/([A-Z])([A-Z][a-z])/', '/[^A-Za-z0-9]+/'], ['$1 $2', '$1 $2', ' '], $key))).' ';
    }

    /** Lower-case, every non-alphanumeric removed: the form a key is compared in. */
    public static function normalised(string $key): string
    {
        return strtolower((string) preg_replace('/[^A-Za-z0-9]/', '', $key));
    }

    /**
     * At most $maxBytes of the text, cleaned BEFORE it is cut: cut first, half a secret matches no pattern and stays. Where even the longer piece ends inside the text, its own end is uncertain in the same way:
     * a value whose closing mark lies further on is hidden to the end, and as much as was read ahead is taken off again, but never what stands before the last hidden value.
     */
    private function redact(string $text, int $maxBytes): string
    {
        $piece = mb_strcut($text, 0, $maxBytes + self::CUT_MARGIN, 'UTF-8');
        if (strlen($piece) === strlen($text)) {
            return mb_strcut($this->clean($text), 0, $maxBytes, 'UTF-8');
        }
        $clean = $this->clean($piece);
        foreach (self::OPEN_ENDS as $pattern => $needs) {
            $clean = strpbrk($clean, $needs) === false ? $clean : preg_replace($pattern, self::REDACTED, $clean) ?? self::REDACTED;
        }
        $hidden = strrpos($clean, self::REDACTED);
        $kept = max($hidden === false ? 0 : $hidden + strlen(self::REDACTED), strlen($clean) - self::CUT_MARGIN);

        return mb_strcut($clean, 0, min($kept, $maxBytes), 'UTF-8');
    }

    private function clean(string $text): string
    {
        $this->check();
        foreach (self::PATTERNS as $pattern) {
            $replaced = preg_replace($pattern, self::REDACTED, $text);
            if ($replaced === null) {
                // The regex engine gave up (backtrack or JIT limit): fail closed, never pass the text through.
                throw new RuntimeException('scrub pattern failed: '.preg_last_error_msg());
            }
            $text = $replaced;
        }

        return $this->applyRules($text);
    }

    /** The client's value patterns, after the built-ins, with the JIT off so the backtrack limit holds: a rule that gives up fails the scrub of that value, which is redacted whole. */
    private function applyRules(string $text): string
    {
        $patterns = [];
        foreach ($this->rules as $rule) {
            if ($rule->kind === 'value_pattern') {
                $patterns[] = $rule->expression();
            }
        }
        if ($patterns === [] || $this->structural) {
            return $text;
        }

        return PiiRule::guarded(function () use ($patterns, $text): string {
            foreach ($patterns as $pattern) {
                $this->check();
                $replaced = preg_replace($pattern, self::REDACTED, $text);
                if ($replaced === null) {
                    throw new RuntimeException('scrub pattern failed: '.preg_last_error_msg());
                }
                $text = $replaced;
            }

            return $text;
        });
    }
}
