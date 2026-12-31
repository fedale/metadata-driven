<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\SystemLog;

use App\Shared\SystemLog\SecretValue;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;

/**
 * What a command was given, for a log: its arguments and the options typed, a secret's value
 * masked. Read from the parsed input, not from the line typed: a mistyped "--pasword=…" isn't in it.
 */
final class GivenInput
{
    /** The application's own options, the same for every command. */
    private const array GLOBAL_OPTIONS = ['help', 'silent', 'quiet', 'verbose', 'version', 'ansi', 'no-interaction', 'env', 'no-debug', 'profile'];

    /**
     * @return array<string, mixed>
     */
    public static function of(Command $command, InputInterface $input): array
    {
        $given = [];
        foreach ($input->getArguments() as $name => $value) {
            if ('command' !== $name && null !== $value && [] !== $value) {
                $given[(string) $name] = $value;
            }
        }
        $definition = $command->getDefinition();
        foreach ($input->getOptions() as $name => $value) {
            // What was typed, not every default.
            if ($definition->hasOption($name) && $definition->getOption($name)->getDefault() !== $value && !\in_array($name, self::GLOBAL_OPTIONS, true)) {
                $given['--'.$name] = $value;
            }
        }

        return self::masked($given);
    }

    /**
     * A secret's value is masked: an input named like one, and the value of a setting whose
     * key or namespace is (setting:set app.mail_password …). Every other value has the
     * credentials of its URLs masked, the names being only a guess.
     *
     * @param array<string, mixed> $given
     *
     * @return array<string, mixed>
     */
    private static function masked(array $given): array
    {
        $settingNames = array_filter([$given['key'] ?? null, $given['namespace'] ?? null], \is_string(...));
        $secretSetting = SecretValue::isSecret(...$settingNames);
        foreach ($given as $name => $value) {
            $given[$name] = SecretValue::isSecret(ltrim($name, '-')) || ($secretSetting && 'value' === $name)
                ? SecretValue::MASK
                : self::maskedInside($value);
        }

        return $given;
    }

    /**
     * A value that carries names of its own: "password=…" (workflow:run --input), the line of
     * another command (workspace:run -- user:create … --password …), a JSON object.
     */
    private static function maskedInside(mixed $value): mixed
    {
        if (\is_array($value)) {
            $masked = [];
            $afterSecret = false;
            foreach ($value as $name => $item) {
                $masked[$name] = $afterSecret || (\is_string($name) && SecretValue::isSecret($name)) ? SecretValue::MASK : self::maskedInside($item);
                // "--password" or a setting's name alone: its value is the next one.
                $afterSecret = \is_string($item) && 1 === preg_match('/^[^=\s]+$/', $item) && SecretValue::isSecret($item);
            }

            return $masked;
        }
        if (!\is_string($value)) {
            return $value;
        }
        $decoded = 1 === preg_match('/^\s*[{\[]/', $value) ? json_decode($value, true) : null;
        if (\is_array($decoded)) {
            $masked = self::maskedInside($decoded);

            return $masked === $decoded ? $value : json_encode($masked, \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE | \JSON_PARTIAL_OUTPUT_ON_ERROR);
        }
        // Not an address: its credentials may have a "=" in them, and are masked whole below.
        if (1 === preg_match('~^([^=\s/]+)=(.*)$~s', $value, $match)) {
            $inside = SecretValue::isSecret($match[1]) ? SecretValue::MASK : self::maskedInside($match[2]);

            return $match[1].'='.(\is_string($inside) ? $inside : SecretValue::MASK);
        }

        // The credentials first, whole; then the secrets of its query: "https://example.com/index.json?token=…".
        $scrubbed = SecretValue::scrubbed($value);

        return preg_replace_callback(
            '~([^=\s/?&#;:@]+)=([^&#\s]*)~',
            static fn (array $pair): string => SecretValue::isSecret($pair[1]) ? $pair[1].'='.SecretValue::MASK : $pair[0],
            \is_string($scrubbed) ? $scrubbed : SecretValue::MASK,
        ) ?? SecretValue::MASK;
    }
}
