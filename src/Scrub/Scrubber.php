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

    /**
     * Laravel interpolates a QueryException's bindings UNQUOTED, so in its SQL part a value cannot be told from SQL. What is KEPT is the shape up to the first place a value can stand: quoted names, a table's name, an INSERT's
     * column list, the words listed here, and the keyword that takes values. Everything after it goes, to the end, whatever it holds. {QUOTED} and {NAME} are filled by {@see self::sqlRule()}.
     * A table or alias is not taken where a selected value can stand (`select from …`, `, as …`). LINEAR: possessive throughout, and what follows the shape is taken in one pass.
     */
    private const SQL = '/\bSQL:\s*+(?>
            \s++ | [,().*;]
          | into\b\s++{NAME}(?:\s*+\((?>\s*+{NAME}\s*+,)*+\s*+{NAME}\s*+\))?+
          | (?<!select\s)(?<!distinct\s)(?<!by\s)(?<![,(]\s)(?<![,(])(?:from|join|as)\b\s++{NAME}
          | (?:update|table)\b\s++{NAME}
          | on\b\s++{QUOTED}(?>\.{QUOTED})*+\s*+=\s*+{QUOTED}(?>\.{QUOTED})*+
          | (?:count|max|min|sum|avg)\b(?=\s*+\()
          | (?:limit|offset)\b\s++\d{1,9}+\b
          | select\b\s++1\b(?!\.)
          | (?:select|distinct|insert|ignore|delete|from|left|right|inner|outer|cross|join|union|all|exists|alter|create|drop|truncate|table|column|add|index|unique|constraint|update|into|order|group|by|asc|desc|for|aggregate)\b
          | {QUOTED}(?>\.(?>{QUOTED}|\*))*+
        )*+
        (?:(?:values|set|where|having|in|like|between)\b)?+
        \K(?>[\s\S]+(?=\)\s*+\z)|(?!\)\s*+\z)[\s\S]++)/ix';

    /** Laravel's own end of a database's message: `(Connection: …, SQL: …` or `(SQL: …`. The last one; what stands before it is the database's sentence. */
    private const SUFFIX = '/\A([\s\S]*)(\s\((?:Connection: [^)\n]{0,300}?(?:, SQL: [\s\S]*+|\)\s*+\z)|SQL: [\s\S]*+))\z/';

    /**
     * What the databases say they were given, in their sentence (before Laravel's SQL part). Where a value stands in quotes the quotes stay, so that the message groups as it did; the first four take the quotes too,
     * as they always have.
     */
    private const DATABASE = [
        // MySQL, MariaDB. Where the value may hold quotes, these take all there is between the first and the last.
        '/\bDuplicate entry \K\'(?>[\s\S]*\'(?= for key\b)|[\s\S]*+)/',
        '/\bIncorrect [A-Za-z0-9_ ]{1,30} value: \K\'(?>[\s\S]*\'(?= for column\b)|[\s\S]*+)/',
        '/\bTruncated incorrect [A-Za-z0-9_ ]{1,30} value: \'\K(?>[\s\S]*(?=\'(?:\.|\s*+(?:CONTEXT:|LINE \d|\z)))|[\s\S]*+)/',
        '/\bsyntax to use near \'\K(?>[\s\S]*(?=\' at line \d)|[\s\S]*+)/',
        '/\bUnknown column \'\K(?>[\s\S]*(?=\' in \')|[\s\S]*+)/',
        '/\bIllegal [a-z]{1,20} \'\K(?>[\s\S]*(?=\' value found)|[\s\S]*+)/',
        '/\bout of range in \'\K(?>[\s\S]*(?=\'\s*+\z)|[\s\S]*+)/',
        '/\bXPATH syntax error: \'\K(?>[\s\S]*(?=\'\s*+\z)|[\s\S]*+)/',
        // PostgreSQL.
        '/\binvalid input (?:syntax for(?: type)?|value for enum)[\w ]{0,40}: \K"(?>[\s\S]*"(?=\s*+(?:CONTEXT:|LINE \d|\z))|[\s\S]*+)/',
        '/\b(?:out of range|malformed (?:array|record|range) literal): "\K(?>[\s\S]*(?="(?:\.|\s*+(?:CONTEXT:|LINE \d|\z)))|[\s\S]*+)/',
        '/\bvalue \K"[0-9.+\-]{1,64}+"(?= is out of range\b)/',
        '/\bvalue "\K[^"\n]{0,400}+(?=" is out of range\b)/',
        '/\binvalid value "\K(?>[\s\S]*(?=" for ")|[\s\S]*+)/',
        '/\binvalid value for parameter "\w{1,60}+": "\K(?>[\s\S]*(?="(?:\.|\s*+(?:CONTEXT:|LINE \d|\z)))|[\s\S]*+)/',
        '/\btime zone "\K(?>[\s\S]*(?=" not recognized)|[\s\S]*+)/',
        '/\bunit "\K(?>[\s\S]*(?=" not recognized)|[\s\S]*+)/',
        '/\bunterminated (?:quoted string|quoted identifier) at or near "\K(?>[\s\S]*(?="(?:\.|\s*+(?:CONTEXT:|LINE \d|\z)))|[\s\S]*+)/',
        '/\bparameter \$\d{1,5}+ = \'\K(?>[\s\S]*(?=\'(?:\.|\s*+(?:CONTEXT:|LINE \d|\z)))|[\s\S]*+)/',
        '/\bKey \([^\n]{0,200}?\)=\(\K(?>[\s\S]{0,400}(?=\) (?:already exists|is (?:not present|still referenced)))|[\s\S]*+)/i',
        '/\bCONTEXT:\s*+\K(?!\[REDACTED\]\z)[\s\S]++/',
        '/\bFailing row contains \(\K(?>[\s\S]*(?=\)\.?\s*+(?:CONTEXT:|\z))|[\s\S]*+)/',
        '/\bsyntax error at or near "\K(?>[\s\S]*(?="\s*+(?:LINE \d|\z))|[\s\S]*+)/',
        '/\bLINE \d{1,9}+: \K[\s\S]++/',
        '/\bmissing FROM-clause entry for table "\K(?>[\s\S]*(?="(?:\.|\s*+(?:CONTEXT:|LINE \d|\z)))|[\s\S]*+)/',
        // SQLite says an unquoted dotted VALUE is a column, so here every name goes.
        '/(?<!at or )\bnear "\K(?>[\s\S]*(?=": syntax error)|[\s\S]*+)/',
        '/\bunrecognized token: "\K(?>[\s\S]*(?="(?:\.|\s*+(?:CONTEXT:|LINE \d|\z)))|[\s\S]*+)/',
        '/\b(?:no such column:|has no column named) \K[\s\S]++/',
        // SQL Server.
        '/\bIncorrect syntax near \'\K(?>[\s\S]*(?=\'(?:\.|\s*+(?:CONTEXT:|LINE \d|\z)))|[\s\S]*+)/',
        '/\bInvalid column name \'\K(?>[\s\S]*(?=\'\.)|[\s\S]*+)/',
        '/\bConversion failed when converting [\w ]{0,60}?value \'\K(?>[\s\S]*(?=\' to data type)|[\s\S]*+)/',
        '/\bThe conversion of the [\w ]{0,30}?value \'\K(?>[\s\S]*(?=\' overflowed)|[\s\S]*+)/',
        '/\bUnclosed quotation mark after the character string \'\K(?>[\s\S]*(?=\'(?:\.|\s*+(?:CONTEXT:|LINE \d|\z)))|[\s\S]*+)/',
        '/\bThe duplicate key value is \(\K(?>[\s\S]*(?=\)\.\s*+\z)|[\s\S]*+)/',
        '/\bTruncated value: \'\K(?>[\s\S]*(?=\'(?:\.|\s*+(?:CONTEXT:|LINE \d|\z)))|[\s\S]*+)/',
        // MongoDB, Mongoose, Prisma (whose validation error prints the whole call: its first line and last paragraph stay).
        '/\bdup key: \K\{[\s\S]*+/',
        '/\bfailed for value \K(?!\[REDACTED\])(?>[\s\S]*(?= \(type \w{1,40}\) at path\b| at path ")|[\s\S]*+)/',
        '/`\K(?!\[REDACTED\])[^`]{0,400}+(?=` is not a valid enum value)/',
        '/\bunknown (?:top level )?operator: \K[\s\S]++/',
        '/\bInvalid `[^`\n]{0,80}+` invocation[^\n]*+\n\K(?=[\s\S]*?\{)(?!\[REDACTED\]\n)[\s\S]*(?=\n[^\n]*+\z)/',
    ];

    /**
     * A database's sentence, by how it begins or a mark it carries. In one, what stands in quotes goes unless the whole sentence is one of {@see self::WHOLE}: `for key 'users_email_unique'` stays, `time zone "…"` goes.
     */
    private const IS_DATABASE = '/SQLSTATE\[|You have an error in your SQL syntax|\bE11000 |\bnear "|\bSQL: |\b(?:ERROR|DETAIL|CONTEXT): |\bGeneral error: |\A\d{4} |\[Microsoft\]|\b(?:XPATH syntax error|Unclosed quotation mark|The conversion of the|Conversion failed|Incorrect syntax near|Invalid column name|Truncated value|Truncated incorrect|Illegal \w+ |Incorrect [\w ]{0,40}value: )|\bKey \(|\bThe duplicate key value|\b(?:no such column|Unknown column|Duplicate entry|missing FROM-clause|Failing row contains|invalid input (?:syntax|value)|out of range(?:: "| in \'| for type )|syntax error at or near)\b|\btime zone "|\bcolumn "/';

    /**
     * The only quoted names that stay: whole sentences of a database in which a value cannot stand, as the words before the quote and after it. `column "x" does not exist`, `for table "x"` and `Unknown table 'x'`
     * can each hold a value, so a schema word alone is not enough.
     */
    private const WHOLE = [
        ['/\brelation $/', '/\A (?:does not exist|already exists)/'],
        ['/\bcolumn $/', '/\A of relation "/'],
        ['/["\]] of relation $/', '//'],
        ['/\bnull value in column $/', '/\A (?:of relation|violates) /'],
        ['/\bviolates (?:unique |foreign key |check |exclusion )?constraint $|\bfor key $|\bKEY constraint $|\bserver (?:at|on socket) $/', '//'],
        ['/\b(?:insert or update|update or delete) on table $|\brow for relation $/', '/\A violates /'],
        ['/\bis (?:not present in|still referenced from) table $/', '//'],
        ['/\bat path $|\bfor model $/', '//'],
        ['/\bfor parameter $/', '/\A: /'],
        ['/\bTable $/', '/\A (?:doesn\'t exist|already exists)/'],
        ['/\bColumn $/', '/\A cannot be null/'],
        ['/\bField $/', '/\A doesn\'t have a default value/'],
        ['/\bfor column $/', '/\A at row \d/'],
        ['/\bAccess denied for user (?:\'[^\'\n]*\'@)?$/', '//'],
        ['/\bwould be truncated in table (?:\'[^\'\n]*\', column )?$|\bduplicate key in object $/', '//'],
    ];

    /** The classes of a database's errors, by name: a subclass with a name of its own is known by {@see self::databaseError()} where the class can be asked. */
    private const DATABASE_CLASS = '/(?:^|\\\\)(?:PDOException|QueryException|UniqueConstraintViolationException|DeadlockException|mysqli_sql_exception)$|^Doctrine\\\\DBAL\\\\|^MongoDB\\\\Driver\\\\|^(?:MongoServerError|MongoBulkWriteError|MongoError|CastError|SqliteError|DatabaseError|RequestError|QueryFailedError)$|^Sequelize|^PrismaClient/';

    /** Knex writes the query in front of what the database said: that front takes the SQL rule. */
    private const QUERY_FIRST = '/\A(?=select\b[\s\S]*?\bfrom\b|insert (?:ignore )?into\b|update\s++\S++\s++set\b|delete\s++from\b|replace\s++into\b|with\s++\S++\s++as\s*+\()([\s\S]*)( - [\s\S]*+)\z/i';

    private const QUOTED_TEXT = '/(?<![\w])(?<q>[\'"])(?<v>(?>(?!\k<q>(?!\w))[\s\S])*+)(?<c>\k<q>|\z)/';

    /** The column names that are values: the quoted name goes although `column` stands before it. */
    private const NO_COLUMN = '/\bcolumn "\K(?>(?!" (?:does not exist|of relation)\b)[\s\S])*+(*SKIP)(?=" does not exist\b)|\bInvalid column name \'\K(?>[\s\S]*(?=\'\.)|[\s\S]*+)|\bmissing FROM-clause entry for table "\K[\s\S]++/';

    /** Applied in order; each is a pair of pattern and replacement. */
    private const PATTERNS = [
        // The bindings of a Laravel QueryException message: Laravel interpolates them UNQUOTED, so a value cannot be told from SQL and the tail goes, from the first keyword that takes values to the clause's closing
        // bracket. The SQL's shape before it stays. Linear: one lazy run per `SQL:`, and the tail always ends at the line's end.
        '/\bSQL:[^\n]*?\s(?:values|set|where|having|in|like|between)\b\K[^\n]*?(?=\)\s*$|$)/im',
        // What a database says it was given: `Duplicate entry 'x' for key`, `invalid input syntax for type integer: "x"`, `Incorrect date value: 'x' for column`, `value "1" is out of range`.
        '/\bDuplicate entry \K\'(?:[^\n]{0,400}\'(?= for key\b)|[^\n]*+)/',
        '/\bIncorrect [a-z]{1,20} value: \K\'(?:[^\n]{0,400}\'(?= for column\b)|[^\n]*+)/',
        '/\binvalid input (?:syntax for(?: type)?|value for enum)[\w ]{0,40}: \K"(?:[^"\n]|"(?=[A-Za-z]))*+"/',
        '/\bvalue \K"[0-9.+\-]{1,64}"(?= is out of range\b)/',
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
    public function scrubText(string $text, int $maxBytes = self::MAX_MESSAGE_BYTES, bool $database = false): string
    {
        $this->start();

        return $this->redactOrMark($text, $maxBytes, message: true, database: $database);
    }

    /** Is this error a database's, or one that wraps a database's? A wrapper often repeats its text. */
    public static function databaseError(Throwable $e): bool
    {
        for ($i = 0; $e !== null && $i < 10; $i++, $e = $e->getPrevious()) {
            if (self::databaseKind($e) || self::databaseClass($e::class)) {
                return true;
            }
        }

        return false;
    }

    /** A driver's own exception, or one that extends or implements it. Named as text: the application need not have the package. */
    private static function databaseKind(Throwable $e): bool
    {
        foreach (['PDOException', 'mysqli_sql_exception', 'Doctrine\DBAL\Exception', 'MongoDB\Driver\Exception\Exception'] as $class) {
            if ($e instanceof $class) {
                return true;
            }
        }

        return false;
    }

    /** By the class's name alone, for an event that waits to be sent. */
    public static function databaseClass(string $class): bool
    {
        return preg_match(self::DATABASE_CLASS, $class) !== 0;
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
    private function redactOrMark(string $text, int $maxBytes, bool $message = false, bool $database = false): string
    {
        try {
            return $this->redact($text, $maxBytes, $message, $database);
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
    private function redact(string $text, int $maxBytes, bool $message = false, bool $database = false): string
    {
        $piece = mb_strcut($text, 0, $maxBytes + self::CUT_MARGIN, 'UTF-8');
        if (strlen($piece) === strlen($text)) {
            return mb_strcut($this->clean($text, $message, $database), 0, $maxBytes, 'UTF-8');
        }
        $clean = $this->clean($piece, $message, $database);
        foreach (self::OPEN_ENDS as $pattern => $needs) {
            $clean = strpbrk($clean, $needs) === false ? $clean : preg_replace($pattern, self::REDACTED, $clean) ?? self::REDACTED;
        }
        $hidden = strrpos($clean, self::REDACTED);
        $kept = max($hidden === false ? 0 : $hidden + strlen(self::REDACTED), strlen($clean) - self::CUT_MARGIN);

        return mb_strcut($clean, 0, min($kept, $maxBytes), 'UTF-8');
    }

    /** @param  bool  $message  an exception message as it is SENT: the database rules apply. The hashed text ({@see self::floorText()}) keeps the rules it always had. */
    private function clean(string $text, bool $message = false, bool $database = false): string
    {
        $this->check();
        if ($message) {
            $text = self::database($text, $database, fn (?string $done): string => $done ?? throw new RuntimeException('scrub pattern failed: '.preg_last_error_msg()));
        }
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

    /**
     * A database error's message without what it was given. The named sentences run on every text; what else stands in quotes goes where the error's class or its words say a database wrote it.
     * $done is given each result of a pattern, null when the engine gave up: a failed pattern never lets the text through.
     */
    private static function database(string $message, bool $class, \Closure $done): string
    {
        $text = $done(preg_replace(self::sqlRule($message), self::REDACTED, $message));
        $front = preg_match(self::QUERY_FIRST, $text, $knex);
        if ($front === 1) {
            $query = 'SQL: '.$knex[1];
            $text = substr($done(preg_replace(self::sqlRule($query), self::REDACTED, $query)), 5).$knex[2];
        }
        $suffix = preg_match(self::SUFFIX, $text, $parts);
        $words = preg_match(self::IS_DATABASE, $text);
        if ($front === false || $suffix === false || $words === false) {
            $done(null);
        }
        [$sentence, $sql] = $suffix === 1 ? [$parts[1], $parts[2]] : [$text, ''];
        foreach ([...self::DATABASE, self::NO_COLUMN] as $pattern) {
            $sentence = $done(preg_replace($pattern, self::REDACTED, $sentence));
        }
        if (! $class && $words === 0) {
            return $sentence.$sql;
        }
        $subject = $sentence;
        $sentence = $done(preg_replace_callback(self::QUOTED_TEXT, function (array $m) use ($subject): string {
            [$found, $at] = $m[0];
            [$q, $v, $c] = [$m['q'][0], $m['v'][0], $m['c'][0]];
            if ($v === '' || $v === self::REDACTED || preg_match('/\A(?:field list|where clause|order clause|on clause|having clause|group statement)\z/', $v) === 1) {
                return $found;
            }
            $before = substr($subject, max(0, $at - 160), min($at, 160));
            $after = substr($subject, $at + strlen($found), 40);
            foreach ($c === '' ? [] : self::WHOLE as [$first, $then]) {
                if (preg_match($first, $before) === 1 && preg_match($then, $after) === 1) {
                    return $found;
                }
            }

            return $q.self::REDACTED.$c;
        }, $sentence, flags: PREG_OFFSET_CAPTURE));

        return $sentence.$sql;
    }

    /**
     * The SQL rule for this message. A double quote is a NAME only where the database is known to be PostgreSQL, SQLite or SQL Server, by the connection's name or by its own words; everywhere else, a connection
     * with a name of its own included, it holds a value.
     */
    private static function sqlRule(string $message): string
    {
        $known = preg_match('/\bConnection: (?:pgsql|sqlite|sqlsrv)\b|SQLSTATE\[[0-9A-Z]{5}\]:[^\n]{0,80}?\bERROR: |General error: 1 (?:no such|near "|table )|\[Microsoft\]/', $message) === 1;
        // A backtick in the SQL is MySQL's quoting.
        $from = stripos($message, 'SQL:');
        $names = $known && ($from === false || strpos($message, '`', $from) === false);
        $quoted = '(?:`[^`]*+`|\[[^\]\n]*+\]'.($names ? '|"[^"\n]*+"' : '').')';

        return strtr(self::SQL, ['{QUOTED}' => $quoted, '{NAME}' => '(?>'.$quoted.'|[A-Za-z_][\w$]*+)(?>\.(?>'.$quoted.'|[A-Za-z_][\w$]*+))*+']);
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
