<?php

declare(strict_types=1);

namespace Tcrawf\Zebra\IssueKey;

/**
 * Finds issue keys such as ABC-1234 in text.
 */
final class IssueKeyExtractor
{
    /**
     * Names of standards that look like issue keys, e.g. UTF-8, SHA-256, ISO-8601 or CVE-2025-1234.
     */
    private const string NOT_ISSUE_KEYS = 'UTF|SHA|ISO|DIN|RFC|CVE|WCAG|HTTP|COVID';

    /**
     * Two to ten uppercase letters and digits that start with two letters, a hyphen, and a number.
     * The key must be a word of its own. "SA-" excludes Drupal security advisories (SA-CORE-2025-001).
     */
    private const string PATTERN = '/(?<![\p{L}\p{N}])(?<!SA-)(?!(?:' . self::NOT_ISSUE_KEYS . ')-)'
        . '[A-Z]{2}[A-Z0-9]{0,8}-\d+(?![\p{L}\p{N}])/u';

    /**
     * @param string $text
     * @return list<string> Unique issue keys in the order they appear
     */
    public static function extract(string $text): array
    {
        if (preg_match_all(self::PATTERN, $text, $matches) === false) {
            return [];
        }

        return array_values(array_unique($matches[0]));
    }
}
