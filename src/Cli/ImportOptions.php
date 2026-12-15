<?php

declare(strict_types=1);

namespace EnrolmentSync\Cli;

/**
 * The arguments of `import --file <csv> [--dry-run] [--format=json|text]`.
 */
final readonly class ImportOptions
{
    private const FORMATS = ['json', 'text'];

    /**
     * @param string $format "json" or "text"
     */
    public function __construct(
        public string $file,
        public bool $dryRun,
        public string $format,
    ) {
    }

    /**
     * Options can come in any order. A value can follow its option as the next argument
     * (--file data.csv) or after an equals sign (--file=data.csv).
     *
     * @param list<string> $args the arguments after "import"
     * @throws UsageException
     */
    public static function parse(array $args): self
    {
        $given = [];
        for ($i = 0; $i < count($args); $i++) {
            // "--format=text" splits into "--format" and "text"; "--dry-run" has no value.
            [$name, $value] = array_pad(explode('=', $args[$i], 2), 2, null);
            if (!in_array($name, ['--file', '--format', '--dry-run'], true)) {
                throw new UsageException("Unknown argument \"{$args[$i]}\".");
            }
            if (array_key_exists($name, $given)) {
                throw new UsageException("{$name} is given more than once.");
            }
            if ($name === '--dry-run') {
                if ($value !== null) {
                    throw new UsageException('--dry-run takes no value.');
                }
                $given[$name] = true;
                continue;
            }
            $value ??= $args[++$i] ?? '';
            if ($value === '') {
                throw new UsageException("{$name} needs a value.");
            }
            $given[$name] = $value;
        }

        if (!isset($given['--file'])) {
            throw new UsageException('import needs --file <csv>.');
        }
        $format = $given['--format'] ?? 'json';
        if (!in_array($format, self::FORMATS, true)) {
            throw new UsageException("--format must be json or text, not \"{$format}\".");
        }

        return new self($given['--file'], isset($given['--dry-run']), $format);
    }
}
