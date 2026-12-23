<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Tests\Translation;

use PHPUnit\Framework\TestCase;
use RZ\Roadiz\CoreBundle\Enum\NodeStatus;
use Symfony\Component\Translation\Loader\XliffFileLoader;
use Symfony\Component\Translation\Translator;

/**
 * Messages written by Core (logs, warnings, constraint violations) must be translated by the Core catalogs alone:
 * a headless project does not load the back-office ones.
 *
 * Keys are found as single-quoted literals: a key built at runtime (concatenation, sprintf, variable) is not seen.
 */
final class CoreCatalogTest extends TestCase
{
    private const string CORE_DIR = __DIR__.'/../..';
    // Any single-quoted literal, escaped quotes included: keys may lack dots, start with %, or hold {{ }} placeholders.
    private const string KEY = "'((?:[^'\\\\\\n]|\\\\.)+)'";
    /**
     * Private helpers translating a key received as argument: file => method => argument index => domain.
     * Literals passed at that index, directly or as ternary branches, are keys.
     */
    private const array HELPERS = [
        'Attribute/AttributeManager.php' => ['log' => [1 => 'messages', 2 => 'messages'], 'violation' => [1 => 'validators']],
        'CustomForm/CustomFormManager.php' => [
            'log' => [1 => 'messages'],
            'logField' => [1 => 'messages'],
            'violation' => [0 => 'validators'],
        ],
        'Document/DocumentEmbedder.php' => ['log' => [1 => 'messages']],
        'Document/DocumentFileRules.php' => ['uploadViolation' => [1 => 'validators']],
        'Document/DocumentUpdater.php' => ['log' => [1 => 'messages'], 'violation' => [1 => 'validators']],
        'Document/DocumentUploader.php' => ['log' => [1 => 'messages'], 'urlViolation' => [1 => 'validators']],
        'Folder/FolderManager.php' => ['log' => [1 => 'messages'], 'violation' => [1 => 'validators']],
        'Node/NodeAttributeManager.php' => ['log' => [1 => 'messages'], 'violation' => [1 => 'validators']],
        'Node/NodeDuplicatorService.php' => ['violation' => [1 => 'validators']],
        'Node/NodeMoverService.php' => ['violation' => [1 => 'validators']],
        'Node/NodeRealmManager.php' => ['log' => [1 => 'messages']],
        'Node/NodeTranstyperService.php' => ['violation' => [1 => 'validators']],
        'Node/SharedBlockManager.php' => ['violation' => [2 => 'validators']],
        'NodeSource/NodesSourcesUpdater.php' => ['violation' => [3 => 'validators']],
        'Realm/RealmManager.php' => ['log' => [1 => 'messages'], 'violation' => [1 => 'validators']],
        'NodeType/NodeTypeDecoratorManager.php' => ['log' => [1 => 'messages'], 'violation' => [1 => 'validators']],
        'Redirection/RedirectionManager.php' => ['log' => [1 => 'messages']],
        'Setting/SettingManager.php' => ['log' => [1 => 'messages'], 'violation' => [1 => 'validators']],
        'Tag/TagManager.php' => ['log' => [1 => 'messages'], 'violation' => [1 => 'validators']],
        'Translation/TranslationManager.php' => ['log' => [1 => 'messages'], 'violation' => [1 => 'messages']],
        'User/UserGroupManager.php' => [
            'log' => [1 => 'messages'],
            'logRole' => [1 => 'messages'],
            'logUser' => [1 => 'messages'],
            'violation' => [0 => 'messages'],
        ],
        'User/UserManager.php' => ['log' => [1 => 'messages'], 'violation' => [0 => 'messages']],
        'Webhook/WebhookManager.php' => ['log' => [1 => 'messages'], 'violation' => [1 => 'validators']],
    ];
    /**
     * Methods translating a variable whose keys come from elsewhere: file => methods.
     */
    private const array NOT_HELPERS = [
        'Enum/NodeStatus.php' => ['trans'], // its labels, listed by provideDomains()
        'Form/Error/FormErrorSerializer.php' => ['getConstraintViolations', 'getErrorsAsArray'], // form errors
        'Liform/PlaceholderTranslationExtension.php' => ['apply'], // form placeholders
        'Node/NodeStatusTransitioner.php' => ['plan'], // workflow blockers, listed by provideDomains()
        'TwigExtension/TransChoiceExtension.php' => ['transchoice'], // keys of its Twig callers
    ];
    /**
     * Files whose literal violations are not shown to editors.
     */
    private const array UNTRANSLATED = [
        'Repository/NodeTypeFilesRepository.php', // developer error when exporting node-type files
    ];
    /**
     * Literals matched by the patterns that are not translation keys.
     */
    private const array NOT_KEYS = [
        'Authentication required.', // JSON response body of RoadizAuthenticator
    ];

    /**
     * @return iterable<string, array{string, string, list<string>}>
     */
    public static function provideDomains(): iterable
    {
        $patterns = [
            // Default domain of TranslatorInterface::trans()
            'messages' => ['/->trans\(\s*'.self::KEY."(?![^)]*'(?:validators|security)')/"],
            // Constraint messages are translated by the validator
            'validators' => [
                '/public string \$\w*[mM]essage\w*\s*=\s*'.self::KEY.'/',
                '/\bmessage\w*:\s*'.self::KEY.'/',
                "/'message\\w*'\\s*=>\\s*".self::KEY.'/',
                '/(?:buildViolation|addViolation)\(\s*'.self::KEY.'/',
                '/->trans\\(\\s*'.self::KEY."(?=[^)]*'validators')/",
                // Its template is handed to NodesSourcesUpdater::violation()
                '/new InvalidFieldValueException\(\s*'.self::KEY.'/',
                // Workflow blockers, translated by NodeStatusTransitioner
                '/new TransitionBlocker\(\s*'.self::KEY.'/',
            ],
        ];
        $keys = [
            // NodeStatus::trans()
            'messages' => array_map(fn (NodeStatus $status): string => $status->getLabel(), NodeStatus::cases()),
            // TransitionBlocker::createBlockedByMarking(), translated by NodeStatusTransitioner
            'validators' => ['The marking does not enable the transition.'],
        ];
        $files = [
            'messages' => '/translations/core/messages',
            'validators' => '/translations/validators',
        ];
        foreach ($patterns as $domain => $domainPatterns) {
            $keys[$domain] = array_values(array_diff(
                array_unique([...$keys[$domain], ...self::matchedKeys($domainPatterns), ...self::helperKeys($domain)]),
                self::NOT_KEYS
            ));
        }
        foreach (['en', 'fr'] as $locale) {
            foreach ($files as $domain => $file) {
                yield $domain.' '.$locale => [$file.'.'.$locale.'.xlf', $locale, $keys[$domain]];
            }
        }
    }

    /**
     * @param list<string> $keys
     *
     * @dataProvider provideDomains
     */
    public function testKeysUsedByCoreAreInTheCoreCatalog(string $catalog, string $locale, array $keys): void
    {
        self::assertNotEmpty($keys);
        $translator = new Translator($locale);
        $translator->addLoader('xliff', new XliffFileLoader());
        $translator->addResource('xliff', self::CORE_DIR.$catalog, $locale);

        $catalogue = $translator->getCatalogue($locale);
        $missing = array_values(array_filter($keys, fn (string $key): bool => !$catalogue->defines($key)));
        self::assertSame([], $missing, sprintf('Keys without translation in %s.', $catalog));
    }

    /**
     * A method translating a variable must be declared in HELPERS (or NOT_HELPERS), or its keys go unchecked. The
     * variable must be one of its parameters, passed as is, and HELPERS must name exactly those parameter indexes.
     */
    public function testEveryTranslatingHelperIsDeclared(): void
    {
        $errors = [];
        foreach (self::sourceFiles() as $path => $content) {
            $tokens = self::tokens($content);
            $method = null;
            $parameters = [];
            /** @var array<string, list<int>> $translated method => indexes of the parameters it translates */
            $translated = [];
            foreach ($tokens as $i => $token) {
                if ($token->is(T_FUNCTION) && ($tokens[$i + 1] ?? null)?->is(T_STRING)) {
                    $method = $tokens[$i + 1]->text;
                    $parameters = self::parameters($tokens, $i + 2);
                }
                // $this->translator->trans($variable…) or $translator->trans($variable…)
                if (null === $method || !$token->is(T_OBJECT_OPERATOR) || !\in_array($tokens[$i - 1]->text, ['translator', '$translator'], true)
                    || 'trans' !== ($tokens[$i + 1] ?? null)?->text || !($tokens[$i + 3] ?? null)?->is(T_VARIABLE)
                    || \in_array($method, self::NOT_HELPERS[$path] ?? [], true)) {
                    continue;
                }
                $index = array_search($tokens[$i + 3]->text, $parameters, true);
                if (!\is_int($index) || !\in_array($tokens[$i + 4]->text, [',', ')'], true)) {
                    $errors[] = $path.'::'.$method.' translates something else than one of its parameters';
                    continue;
                }
                $translated[$method][] = $index;
            }
            foreach (array_keys([...$translated, ...self::HELPERS[$path] ?? []]) as $name) {
                $used = array_values(array_unique($translated[$name] ?? []));
                $declared = array_keys(self::HELPERS[$path][$name] ?? []);
                sort($used);
                sort($declared);
                if ($used !== $declared) {
                    $errors[] = sprintf('%s::%s translates parameters [%s], HELPERS declares [%s]', $path, $name, implode(', ', $used), implode(', ', $declared));
                }
            }
        }
        self::assertSame([], array_values(array_unique($errors)));
    }

    /**
     * A violation or a warning built from a literal, sprintf or an untranslated value is shown untranslated: pass it
     * through the translator.
     */
    public function testNoUntranslatedViolationOrWarning(): void
    {
        $untranslated = [];
        foreach (self::sourceFiles() as $path => $content) {
            if (\in_array($path, self::UNTRANSLATED, true)) {
                continue;
            }
            $tokens = self::tokens($content);
            foreach ($tokens as $i => $token) {
                if (!$token->is(T_NEW) || '(' !== ($tokens[$i + 2] ?? null)?->text) {
                    continue;
                }
                $class = $tokens[$i + 1]->text;
                if ('ConstraintViolation' === $class && !self::isTranslatedMessage($tokens, $i + 3, $content)) {
                    $untranslated[] = $path.':'.$token->line;
                }
                if ('CheckResult' === $class) {
                    array_push($untranslated, ...array_map(fn (int $line): string => $path.':'.$line, self::literalWarnings($tokens, $i + 2)));
                }
            }
            foreach (explode("\n", $content) as $line => $text) {
                if (str_contains($text, 'warnings') && preg_match("/(?:\\[\\]\\s*=|\\?\\s*\\[)\\s*(?:sprintf\\(|')/", $text)) {
                    $untranslated[] = $path.':'.($line + 1);
                }
            }
        }
        self::assertSame([], array_values(array_unique($untranslated)));
    }

    /**
     * Variable names of the parameter list opening at $open.
     *
     * @param list<\PhpToken> $tokens
     *
     * @return list<string>
     */
    private static function parameters(array $tokens, int $open): array
    {
        $parameters = [];
        $depth = 0;
        for ($j = $open; $j < count($tokens); ++$j) {
            $depth += match ($tokens[$j]->text) {
                '(', '[' => 1, ')', ']' => -1, default => 0,
            };
            if (0 === $depth) {
                break;
            }
            if (1 === $depth && $tokens[$j]->is(T_VARIABLE)) {
                $parameters[] = $tokens[$j]->text;
            }
        }

        return $parameters;
    }

    /**
     * The message argument at $start is a translator call, the message of another violation (with its template), or a
     * variable holding a translator call.
     *
     * @param list<\PhpToken> $tokens
     */
    private static function isTranslatedMessage(array $tokens, int $start, string $content): bool
    {
        $texts = array_map(fn (\PhpToken $token): string => $token->text, \array_slice($tokens, $start, 11));
        if (['$this', '->', 'translator', '->', 'trans', '('] === \array_slice($texts, 0, 6) || ['$translator', '->', 'trans', '('] === \array_slice($texts, 0, 4)) {
            return true;
        }
        if (!$tokens[$start]->is(T_VARIABLE)) {
            return false;
        }
        $variable = $texts[0];
        if ([$variable, '->', 'getMessage', '(', ')', ',', $variable, '->', 'getMessageTemplate', '(', ')'] === $texts) {
            return true;
        }

        return \in_array($texts[1], [',', ')'], true)
            && 1 === preg_match('/'.preg_quote($variable, '/').'\s*=\s*\$(?:this->)?translator->trans\(/', $content);
    }

    /**
     * Lines of literals or sprintf calls listed in the warnings argument of the CheckResult constructor call opening at
     * $open (third positional argument, or named "warnings").
     *
     * @param list<\PhpToken> $tokens
     *
     * @return list<int>
     */
    private static function literalWarnings(array $tokens, int $open): array
    {
        $lines = [];
        $stack = [];
        $argument = 0;
        $named = null;
        for ($j = $open; $j < count($tokens); ++$j) {
            $token = $tokens[$j];
            if (\in_array($token->text, ['(', '['], true)) {
                // An array literal, not an offset access.
                $isArray = '[' === $token->text && !\in_array($tokens[$j - 1]->text, [']', ')', '}'], true)
                    && !$tokens[$j - 1]->is(T_VARIABLE) && !$tokens[$j - 1]->is(T_STRING);
                $stack[] = $isArray ? 'array' : $token->text;
                continue;
            }
            if (\in_array($token->text, [')', ']'], true)) {
                array_pop($stack);
                if ([] === $stack) {
                    break;
                }
                continue;
            }
            if (1 === count($stack)) {
                if (',' === $token->text) {
                    ++$argument;
                    $named = null;
                } elseif ($token->is(T_STRING) && ':' === ($tokens[$j + 1] ?? null)?->text) {
                    $named = $token->text;
                }
                continue;
            }
            $isWarnings = 'warnings' === $named || (null === $named && 2 === $argument);
            if ($isWarnings && 2 === count($stack) && 'array' === $stack[1]
                && ($token->is(T_CONSTANT_ENCAPSED_STRING) || 'sprintf' === $token->text)) {
                $lines[] = $token->line;
            }
        }

        return $lines;
    }

    /**
     * @param list<string> $patterns
     *
     * @return list<string>
     */
    private static function matchedKeys(array $patterns): array
    {
        $keys = [];
        foreach (self::sourceFiles() as $content) {
            foreach ($patterns as $pattern) {
                preg_match_all($pattern, $content, $matches);
                $keys = [...$keys, ...array_map(stripslashes(...), $matches[1])];
            }
        }

        return $keys;
    }

    /**
     * Literals at the declared argument index of `$this->helper(...)` calls, outside nested parentheses (ternary
     * branches and match arms included).
     *
     * @return list<string>
     */
    private static function helperKeys(string $domain): array
    {
        $keys = [];
        foreach (self::HELPERS as $path => $methods) {
            $tokens = self::tokens((string) file_get_contents(self::CORE_DIR.'/src/'.$path));
            foreach ($tokens as $i => $token) {
                $method = $tokens[$i + 2] ?? null;
                if (!$token->is(T_VARIABLE) || '$this' !== $token->text || !$tokens[$i + 1]->is(T_OBJECT_OPERATOR)
                    || null === $method || !isset($methods[$method->text]) || !($tokens[$i + 3] ?? null)?->is('(')) {
                    continue;
                }
                $depth = 0;
                // Commas of a match body do not separate arguments; its arms are keys.
                $braces = 0;
                $argument = 0;
                for ($j = $i + 3; $j < count($tokens); ++$j) {
                    $text = $tokens[$j]->text;
                    $depth += match ($text) {
                        '(', '[' => 1, ')', ']' => -1, default => 0,
                    };
                    $braces += match ($text) {
                        '{' => 1, '}' => -1, default => 0,
                    };
                    if (0 === $depth) {
                        break;
                    }
                    if (1 === $depth && 0 === $braces && ',' === $text) {
                        ++$argument;
                    } elseif (1 === $depth && $tokens[$j]->is(T_CONSTANT_ENCAPSED_STRING)
                        && $domain === ($methods[$method->text][$argument] ?? null)) {
                        $keys[] = stripslashes(substr($text, 1, -1));
                    }
                }
            }
        }

        return $keys;
    }

    /**
     * @return list<\PhpToken>
     */
    private static function tokens(string $content): array
    {
        return array_values(array_filter(\PhpToken::tokenize($content), fn (\PhpToken $token): bool => !$token->isIgnorable()));
    }

    /**
     * @return iterable<string, string> path relative to src => content
     */
    private static function sourceFiles(): iterable
    {
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(self::CORE_DIR.'/src', \FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            if ($file instanceof \SplFileInfo && 'php' === $file->getExtension()) {
                yield substr($file->getPathname(), strlen(self::CORE_DIR.'/src/')) => (string) file_get_contents($file->getPathname());
            }
        }
    }
}
