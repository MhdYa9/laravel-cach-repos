<?php

namespace MhdYa9\LaravelCachRepos\Support;

use RuntimeException;

final class InterfaceParser
{
    private const BUILTIN_TYPES = [
        'int',
        'float',
        'string',
        'bool',
        'array',
        'callable',
        'iterable',
        'object',
        'mixed',
        'void',
        'never',
        'null',
        'false',
        'true',
        'self',
        'parent',
        'static',
    ];

    /**
     * Parse public method signatures from a PHP interface source string.
     *
     * @return list<array{
     *     name: string,
     *     signature: string,
     *     callArguments: string,
     *     closureUses: string,
     *     paramNames: list<string>,
     *     returnsVoid: bool,
     *     returnsByRef: bool,
     *     isStatic: bool,
     * }>
     */
    public function parseInterface(string $code): array
    {
        $methods = array_column($this->parseDeclarations($code), 'methods');

        return array_merge(...$methods);
    }

    /**
     * Read the requested interface and its parents from source, preferring the nearest declaration.
     *
     * @param  callable(string): ?string  $resolveSource
     * @return list<array{name: string, signature: string, callArguments: string, closureUses: string, paramNames: list<string>, returnsVoid: bool, returnsByRef: bool, isStatic: bool}>
     */
    public function parseHierarchy(string $code, string $interface, callable $resolveSource): array
    {
        $declarations = $this->parseDeclarations($code);
        $pending = [$interface];
        $visited = [];
        $methods = [];

        for ($index = 0; $index < count($pending); $index++) {
            $name = $pending[$index];
            $key = strtolower($name);
            if (isset($visited[$key])) {
                continue;
            }
            $visited[$key] = true;

            if (! isset($declarations[$key])) {
                $source = $resolveSource($name);
                if ($source !== null) {
                    $declarations += $this->parseDeclarations($source);
                }
            }

            $declaration = $declarations[$key] ?? throw new RuntimeException("Could not read source for interface {$name}.");
            array_push($pending, ...$declaration['parents']);

            foreach ($declaration['methods'] as $method) {
                $methods[strtolower($method['name'])] ??= $method;
            }
        }

        return array_values($methods);
    }

    /**
     * @return array<string, array{parents: list<string>, methods: list<array{name: string, signature: string, callArguments: string, closureUses: string, paramNames: list<string>, returnsVoid: bool, returnsByRef: bool, isStatic: bool}>}>
     */
    private function parseDeclarations(string $code): array
    {
        $tokens = $this->tokenize($code);
        $count = count($tokens);

        $namespace = '';
        /** @var array<string, string> $imports */
        $imports = [];
        $declarations = [];

        $braceDepth = 0;
        $namespaceBraceDepth = 0;
        $interface = null;
        $interfaceBraceDepth = 0;
        $isStatic = false;

        for ($i = 0; $i < $count; $i++) {
            $token = $tokens[$i];

            if ($this->isTrivia($token)) {
                continue;
            }

            if ($token['id'] === T_ATTRIBUTE) {
                $i = $this->skipAttribute($tokens, $i);

                continue;
            }

            if ($token['text'] === '{' || $token['id'] === T_CURLY_OPEN || $token['id'] === T_DOLLAR_OPEN_CURLY_BRACES) {
                $braceDepth++;
                $isStatic = false;

                continue;
            }

            if ($token['text'] === '}') {
                $braceDepth--;
                $isStatic = false;
                if ($interface !== null && $braceDepth < $interfaceBraceDepth) {
                    $interface = null;
                } elseif ($interface === null && $namespaceBraceDepth > 0 && $braceDepth < $namespaceBraceDepth) {
                    $namespaceBraceDepth = max(0, $braceDepth);
                    $namespace = '';
                    $imports = [];
                }

                continue;
            }

            if ($token['text'] === ';') {
                $isStatic = false;

                continue;
            }

            if ($interface === null && $braceDepth === $namespaceBraceDepth && $token['id'] === T_NAMESPACE) {
                [$namespace, $i, $endedWithBrace] = $this->readNamespace($tokens, $i + 1);
                $imports = [];
                if ($endedWithBrace) {
                    $braceDepth++;
                    $namespaceBraceDepth = $braceDepth;
                }

                continue;
            }

            if ($interface === null && $braceDepth === $namespaceBraceDepth && $token['id'] === T_USE) {
                $nextAfterUse = $this->findNextNonTrivia($tokens, $i + 1);
                if ($nextAfterUse !== null && $tokens[$nextAfterUse]['text'] !== '(') {
                    [$parsedImports, $i] = $this->readUseStatement($tokens, $i + 1);
                    $imports = array_merge($imports, $parsedImports);

                    continue;
                }
            }

            if ($interface === null && $token['id'] === T_INTERFACE) {
                $prevIndex = $this->findPreviousNonTrivia($tokens, $i - 1);
                if ($prevIndex !== null && $tokens[$prevIndex]['id'] === T_DOUBLE_COLON) {
                    continue;
                }

                $nextIndex = $this->findNextNonTrivia($tokens, $i + 1);
                if ($nextIndex !== null && $tokens[$nextIndex]['id'] === T_STRING) {
                    $bodyOpen = $this->findNextTokenWithText($tokens, $nextIndex + 1, '{');
                    if ($bodyOpen !== null) {
                        $interface = strtolower(ltrim($namespace.'\\'.$tokens[$nextIndex]['text'], '\\'));
                        $declarations[$interface] = [
                            'parents' => $this->parseParentNames($tokens, $nextIndex + 1, $bodyOpen, $namespace, $imports),
                            'methods' => [],
                        ];
                        $isStatic = false;
                        $braceDepth++;
                        $interfaceBraceDepth = $braceDepth;
                        $i = $bodyOpen;
                    }
                }

                continue;
            }

            if ($interface !== null && $braceDepth === $interfaceBraceDepth) {
                if ($token['id'] === T_STATIC) {
                    $isStatic = true;

                    continue;
                }

                if ($token['id'] === T_FUNCTION) {
                    $methodIsStatic = $isStatic;
                    $isStatic = false;

                    $methodInfo = $this->extractMethodNameAndRef($tokens, $i);
                    if ($methodInfo === null) {
                        continue;
                    }

                    $methodName = $methodInfo['name'];
                    $openParen = $this->findNextTokenWithText($tokens, $methodInfo['nameIndex'] + 1, '(');
                    if ($openParen === null) {
                        continue;
                    }

                    [$params, $closeParen] = $this->parseParameters($tokens, $openParen + 1, $namespace, $imports);
                    [$returnType, $endIndex] = $this->parseReturnType($tokens, $closeParen + 1, $namespace, $imports);

                    $paramSignatures = array_map(fn (array $param): string => $param['signature'], $params);
                    $callArguments = implode(', ', array_map(fn (array $param): string => $param['call'], $params));
                    $closureUses = implode(', ', array_map(fn (array $param): string => $param['use'], $params));
                    $paramNames = array_values(array_filter(
                        array_map(fn (array $param): string => $param['name'], $params),
                        fn (string $name): bool => $name !== ''
                    ));
                    $returnSuffix = $returnType !== '' ? ': '.$returnType : '';
                    $staticModifier = $methodIsStatic ? 'static ' : '';
                    $refModifier = $methodInfo['returnsByRef'] ? '&' : '';

                    $declarations[$interface]['methods'][] = [
                        'name' => $methodName,
                        'signature' => sprintf(
                            'public %sfunction %s%s(%s)%s',
                            $staticModifier,
                            $refModifier,
                            $methodName,
                            implode(', ', $paramSignatures),
                            $returnSuffix
                        ),
                        'callArguments' => $callArguments,
                        'closureUses' => $closureUses,
                        'paramNames' => $paramNames,
                        'returnsVoid' => in_array(strtolower($returnType), ['void', 'never'], true),
                        'returnsByRef' => $methodInfo['returnsByRef'],
                        'isStatic' => $methodIsStatic,
                    ];

                    $i = $endIndex;
                }
            }
        }

        return $declarations;
    }

    /**
     * @param  list<array{id: int|string, text: string, offset: int}>  $tokens
     * @param  array<string, string>  $imports
     * @return list<string>
     */
    private function parseParentNames(array $tokens, int $start, int $end, string $namespace, array $imports): array
    {
        $parents = [];
        for ($index = $start; $index < $end; $index++) {
            $token = $tokens[$index];
            if (in_array($token['id'], [T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED, T_NAME_RELATIVE], true)) {
                $parents[] = ltrim($this->resolveTypeName($token['text'], $namespace, $imports), '\\');
            }
        }

        return $parents;
    }

    /**
     * Extract top-level method names defined in the first non-anonymous class in the source.
     *
     * @return list<string>
     */
    public function extractClassMethods(string $code): array
    {
        $tokens = $this->tokenize($code);
        $count = count($tokens);
        $methods = [];

        $inClass = false;
        $braceDepth = 0;
        $classBraceDepth = 0;

        for ($i = 0; $i < $count; $i++) {
            $token = $tokens[$i];

            if ($this->isTrivia($token)) {
                continue;
            }

            if ($token['id'] === T_ATTRIBUTE) {
                $i = $this->skipAttribute($tokens, $i);

                continue;
            }

            if ($token['text'] === '{' || $token['id'] === T_CURLY_OPEN || $token['id'] === T_DOLLAR_OPEN_CURLY_BRACES) {
                $braceDepth++;

                continue;
            }

            if ($token['text'] === '}') {
                $braceDepth--;
                if ($inClass && $braceDepth < $classBraceDepth) {
                    break;
                }

                continue;
            }

            if (! $inClass && $this->isNamedClassDeclaration($tokens, $i)) {
                $bodyOpen = $this->findNextTokenWithText($tokens, $i + 1, '{');
                if ($bodyOpen !== null) {
                    $inClass = true;
                    $braceDepth++;
                    $classBraceDepth = $braceDepth;
                    $i = $bodyOpen;
                }

                continue;
            }

            if ($inClass && $braceDepth === $classBraceDepth && $token['id'] === T_FUNCTION) {
                $methodInfo = $this->extractMethodNameAndRef($tokens, $i);
                if ($methodInfo !== null) {
                    $methods[] = $methodInfo['name'];
                    $i = $methodInfo['nameIndex'];
                }
            }
        }

        return $methods;
    }

    /**
     * Find the byte offset of the closing brace for the first non-anonymous class.
     */
    public function findClassClosingBraceOffset(string $code): ?int
    {
        $tokens = $this->tokenize($code);
        $count = count($tokens);

        $inClass = false;
        $braceDepth = 0;
        $classBraceDepth = 0;

        for ($i = 0; $i < $count; $i++) {
            $token = $tokens[$i];

            if ($this->isTrivia($token)) {
                continue;
            }

            if ($token['id'] === T_ATTRIBUTE) {
                $i = $this->skipAttribute($tokens, $i);

                continue;
            }

            if ($token['text'] === '{' || $token['id'] === T_CURLY_OPEN || $token['id'] === T_DOLLAR_OPEN_CURLY_BRACES) {
                $braceDepth++;

                continue;
            }

            if ($token['text'] === '}') {
                $braceDepth--;
                if ($inClass && $braceDepth < $classBraceDepth) {
                    return $token['offset'];
                }

                continue;
            }

            if (! $inClass && $this->isNamedClassDeclaration($tokens, $i)) {
                $bodyOpen = $this->findNextTokenWithText($tokens, $i + 1, '{');
                if ($bodyOpen !== null) {
                    $inClass = true;
                    $braceDepth++;
                    $classBraceDepth = $braceDepth;
                    $i = $bodyOpen;
                }
            }
        }

        return null;
    }

    /**
     * @return list<array{id: int|string, text: string, offset: int}>
     */
    private function tokenize(string $code): array
    {
        $rawTokens = token_get_all($code);
        $tokens = [];
        $offset = 0;

        foreach ($rawTokens as $token) {
            if (is_array($token)) {
                $tokens[] = [
                    'id' => $token[0],
                    'text' => $token[1],
                    'offset' => $offset,
                ];
                $offset += strlen($token[1]);
            } else {
                $tokens[] = [
                    'id' => $token,
                    'text' => $token,
                    'offset' => $offset,
                ];
                $offset += strlen($token);
            }
        }

        return $tokens;
    }

    /**
     * @param  array{id: int|string, text: string, offset: int}  $token
     */
    private function isTrivia(array $token): bool
    {
        return in_array($token['id'], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true);
    }

    /**
     * @param  list<array{id: int|string, text: string, offset: int}>  $tokens
     */
    private function isNamedClassDeclaration(array $tokens, int $index): bool
    {
        if ($tokens[$index]['id'] !== T_CLASS) {
            return false;
        }

        $prev = $this->findPreviousNonTrivia($tokens, $index - 1);
        if ($prev !== null && in_array($tokens[$prev]['id'], [T_DOUBLE_COLON, T_NEW], true)) {
            return false;
        }

        $next = $this->findNextNonTrivia($tokens, $index + 1);

        return $next !== null && $tokens[$next]['id'] === T_STRING;
    }

    /**
     * @param  list<array{id: int|string, text: string, offset: int}>  $tokens
     */
    private function skipAttribute(array $tokens, int $startIndex): int
    {
        $bracketDepth = 1;
        $count = count($tokens);

        for ($i = $startIndex + 1; $i < $count; $i++) {
            if ($tokens[$i]['text'] === '[') {
                $bracketDepth++;
            } elseif ($tokens[$i]['text'] === ']') {
                $bracketDepth--;
                if ($bracketDepth === 0) {
                    return $i;
                }
            }
        }

        return $count - 1;
    }

    /**
     * @param  list<array{id: int|string, text: string, offset: int}>  $tokens
     * @return array{name: string, returnsByRef: bool, nameIndex: int}|null
     */
    private function extractMethodNameAndRef(array $tokens, int $functionIndex): ?array
    {
        $nextIndex = $this->findNextNonTrivia($tokens, $functionIndex + 1);
        if ($nextIndex === null) {
            return null;
        }

        $returnsByRef = false;
        if ($tokens[$nextIndex]['text'] === '&') {
            $returnsByRef = true;
            $nextIndex = $this->findNextNonTrivia($tokens, $nextIndex + 1);
            if ($nextIndex === null) {
                return null;
            }
        }

        $token = $tokens[$nextIndex];
        if (! is_int($token['id']) || preg_match('/^[a-zA-Z_\x80-\xff][a-zA-Z0-9_\x80-\xff]*$/', $token['text']) !== 1) {
            return null;
        }

        return [
            'name' => $token['text'],
            'returnsByRef' => $returnsByRef,
            'nameIndex' => $nextIndex,
        ];
    }

    /**
     * @param  list<array{id: int|string, text: string, offset: int}>  $tokens
     * @return array{0: string, 1: int, 2: bool}
     */
    private function readNamespace(array $tokens, int $startIndex): array
    {
        $count = count($tokens);
        $name = '';

        for ($i = $startIndex; $i < $count; $i++) {
            $token = $tokens[$i];
            if ($token['text'] === ';') {
                return [trim($name, '\\'), $i, false];
            }
            if ($token['text'] === '{') {
                return [trim($name, '\\'), $i, true];
            }
            if (! $this->isTrivia($token)) {
                $name .= $token['text'];
            }
        }

        return [trim($name, '\\'), $count - 1, false];
    }

    /**
     * @param  list<array{id: int|string, text: string, offset: int}>  $tokens
     * @return array{0: array<string, string>, 1: int}
     */
    private function readUseStatement(array $tokens, int $startIndex): array
    {
        $count = count($tokens);
        $first = $this->findNextNonTrivia($tokens, $startIndex);
        if ($first !== null && in_array($tokens[$first]['id'], [T_FUNCTION, T_CONST], true)) {
            $end = $this->findNextTokenWithText($tokens, $first + 1, ';');

            return [[], $end ?? $count - 1];
        }

        $imports = [];
        $currentPrefix = '';
        $groupBraceDepth = 0;
        $groupTokens = [];
        $clauseTokens = [];

        for ($i = $startIndex; $i < $count; $i++) {
            $token = $tokens[$i];

            if ($this->isTrivia($token)) {
                continue;
            }

            if ($token['text'] === ';' && $groupBraceDepth === 0) {
                if ($clauseTokens !== []) {
                    $this->registerImportClause($clauseTokens, '', $imports);
                }

                return [$imports, $i];
            }

            if ($token['text'] === '{') {
                if ($groupBraceDepth === 0) {
                    $currentPrefix = implode('', array_map(fn (array $t): string => $t['text'], $clauseTokens));
                    $clauseTokens = [];
                    $groupTokens = [];
                }
                $groupBraceDepth++;

                continue;
            }

            if ($token['text'] === '}') {
                if ($groupBraceDepth > 0) {
                    $groupBraceDepth--;
                }
                if ($groupBraceDepth === 0 && $groupTokens !== []) {
                    $this->registerImportClause($groupTokens, $currentPrefix, $imports);
                    $groupTokens = [];
                }

                continue;
            }

            if ($token['text'] === ',' && $groupBraceDepth <= 1) {
                if ($groupBraceDepth === 1) {
                    $this->registerImportClause($groupTokens, $currentPrefix, $imports);
                    $groupTokens = [];
                } else {
                    $this->registerImportClause($clauseTokens, '', $imports);
                    $clauseTokens = [];
                }

                continue;
            }

            if ($groupBraceDepth > 0) {
                $groupTokens[] = $token;
            } else {
                $clauseTokens[] = $token;
            }
        }

        return [$imports, $count - 1];
    }

    /**
     * @param  list<array{id: int|string, text: string, offset: int}>  $tokens
     * @param  array<string, string>  $imports
     */
    private function registerImportClause(array $tokens, string $prefix, array &$imports): void
    {
        if ($tokens === [] || in_array($tokens[0]['id'], [T_FUNCTION, T_CONST], true)) {
            return;
        }

        $fqnParts = [];
        $alias = null;
        $readingAlias = false;

        foreach ($tokens as $token) {
            if ($token['id'] === T_AS) {
                $readingAlias = true;

                continue;
            }

            if ($readingAlias) {
                $alias = $token['text'];
            } else {
                $fqnParts[] = $token['text'];
            }
        }

        $fqn = ltrim($prefix.implode('', $fqnParts), '\\');
        if ($fqn === '') {
            return;
        }

        if ($alias === null || $alias === '') {
            $segments = explode('\\', $fqn);
            $alias = end($segments);
        }

        if ($alias !== false && $alias !== '') {
            $imports[$alias] = $fqn;
        }
    }

    /**
     * @param  list<array{id: int|string, text: string, offset: int}>  $tokens
     * @param  array<string, string>  $imports
     * @return array{0: list<array{name: string, signature: string, call: string, use: string}>, 1: int}
     */
    private function parseParameters(array $tokens, int $startIndex, string $namespace, array $imports): array
    {
        $count = count($tokens);
        $params = [];
        $currentParamTokens = [];
        $parenDepth = 1;
        $bracketDepth = 0;
        $braceDepth = 0;

        for ($i = $startIndex; $i < $count; $i++) {
            $token = $tokens[$i];

            if ($token['id'] === T_ATTRIBUTE) {
                $i = $this->skipAttribute($tokens, $i);

                continue;
            }

            if ($token['text'] === '(') {
                $parenDepth++;
            } elseif ($token['text'] === ')') {
                $parenDepth--;
                if ($parenDepth === 0) {
                    if ($this->hasNonTrivia($currentParamTokens)) {
                        $params[] = $this->buildParameter($currentParamTokens, $namespace, $imports);
                    }

                    return [$params, $i];
                }
            } elseif ($token['text'] === '[') {
                $bracketDepth++;
            } elseif ($token['text'] === ']') {
                $bracketDepth--;
            } elseif ($token['text'] === '{' || $token['id'] === T_CURLY_OPEN || $token['id'] === T_DOLLAR_OPEN_CURLY_BRACES) {
                $braceDepth++;
            } elseif ($token['text'] === '}') {
                $braceDepth--;
            }

            if ($token['text'] === ',' && $parenDepth === 1 && $bracketDepth === 0 && $braceDepth === 0) {
                if ($this->hasNonTrivia($currentParamTokens)) {
                    $params[] = $this->buildParameter($currentParamTokens, $namespace, $imports);
                }
                $currentParamTokens = [];

                continue;
            }

            $currentParamTokens[] = $token;
        }

        return [$params, $count - 1];
    }

    /**
     * @param  list<array{id: int|string, text: string, offset: int}>  $tokens
     * @param  array<string, string>  $imports
     * @return array{name: string, signature: string, call: string, use: string}
     */
    private function buildParameter(array $tokens, string $namespace, array $imports): array
    {
        $varIndex = null;
        foreach ($tokens as $idx => $token) {
            if ($token['id'] === T_VARIABLE) {
                $varIndex = $idx;
                break;
            }
        }

        if ($varIndex === null) {
            return [
                'name' => '',
                'signature' => trim(implode('', array_map(fn (array $t): string => $t['text'], $tokens))),
                'call' => '',
                'use' => '',
            ];
        }

        $varName = $tokens[$varIndex]['text'];
        $beforeVar = array_slice($tokens, 0, $varIndex);
        $afterVar = array_slice($tokens, $varIndex + 1);

        $isByRef = false;
        $isVariadic = false;
        $typeTokens = [];

        foreach ($beforeVar as $token) {
            if ($this->isTrivia($token)) {
                continue;
            }

            if ($token['id'] === T_ELLIPSIS) {
                $isVariadic = true;

                continue;
            }

            // Distinguish pass-by-reference '&' right before the variable/ellipsis
            // from intersection type '&' between two type names.
            if ($token['text'] === '&' && $this->isPassByReferenceToken($beforeVar, $token['offset'])) {
                $isByRef = true;

                continue;
            }

            $typeTokens[] = $token;
        }

        $typeString = $this->formatTypeTokens($typeTokens, $namespace, $imports);

        $defaultValue = '';
        $equalsPos = null;
        foreach ($afterVar as $idx => $token) {
            if ($token['text'] === '=') {
                $equalsPos = $idx;
                break;
            }
        }

        if ($equalsPos !== null) {
            $defaultTokens = array_slice($afterVar, $equalsPos + 1);
            $defaultValue = $this->formatDefaultTokens($defaultTokens, $namespace, $imports);
        }

        $prefix = $typeString !== '' ? $typeString.' ' : '';
        $refPrefix = $isByRef ? '&' : '';
        $variadicPrefix = $isVariadic ? '...' : '';
        $defaultSuffix = $defaultValue !== '' ? ' = '.$defaultValue : '';

        return [
            'name' => $varName,
            'signature' => "{$prefix}{$refPrefix}{$variadicPrefix}{$varName}{$defaultSuffix}",
            'call' => "{$variadicPrefix}{$varName}",
            'use' => "{$refPrefix}{$varName}",
        ];
    }

    /**
     * Determine whether an '&' token before a parameter variable is pass-by-reference
     * rather than an intersection type operator.
     *
     * @param  list<array{id: int|string, text: string, offset: int}>  $beforeVar
     */
    private function isPassByReferenceToken(array $beforeVar, int $ampOffset): bool
    {
        $significant = array_values(array_filter(
            $beforeVar,
            fn (array $t): bool => ! $this->isTrivia($t)
        ));

        $last = end($significant);
        if ($last === false) {
            return false;
        }

        if ($last['offset'] === $ampOffset) {
            return true;
        }

        if ($last['id'] === T_ELLIPSIS) {
            $secondLast = $significant[count($significant) - 2] ?? null;

            return $secondLast !== null && $secondLast['offset'] === $ampOffset;
        }

        return false;
    }

    /**
     * @param  list<array{id: int|string, text: string, offset: int}>  $tokens
     * @param  array<string, string>  $imports
     * @return array{0: string, 1: int}
     */
    private function parseReturnType(array $tokens, int $startIndex, string $namespace, array $imports): array
    {
        $count = count($tokens);
        $next = $this->findNextNonTrivia($tokens, $startIndex);

        if ($next === null || $tokens[$next]['text'] !== ':') {
            $end = $this->findNextTokenWithText($tokens, $startIndex, ';');

            return ['', $end ?? $count - 1];
        }

        $typeTokens = [];
        for ($i = $next + 1; $i < $count; $i++) {
            $token = $tokens[$i];
            if ($token['text'] === ';') {
                return [$this->formatTypeTokens($typeTokens, $namespace, $imports), $i];
            }
            if ($token['text'] === '{') {
                return [$this->formatTypeTokens($typeTokens, $namespace, $imports), $i - 1];
            }
            if (! $this->isTrivia($token)) {
                $typeTokens[] = $token;
            }
        }

        return [$this->formatTypeTokens($typeTokens, $namespace, $imports), $count - 1];
    }

    /**
     * @param  list<array{id: int|string, text: string, offset: int}>  $tokens
     * @param  array<string, string>  $imports
     */
    private function formatTypeTokens(array $tokens, string $namespace, array $imports): string
    {
        $out = '';

        foreach ($tokens as $token) {
            $text = $token['text'];
            if (in_array($text, ['?', '|', '&', '(', ')'], true)) {
                $out .= $text;

                continue;
            }

            $out .= $this->resolveTypeName($text, $namespace, $imports);
        }

        return $out;
    }

    /**
     * @param  list<array{id: int|string, text: string, offset: int}>  $tokens
     * @param  array<string, string>  $imports
     */
    private function formatDefaultTokens(array $tokens, string $namespace, array $imports): string
    {
        $start = 0;
        $end = count($tokens) - 1;

        while ($start <= $end && $this->isTrivia($tokens[$start])) {
            $start++;
        }
        while ($end >= $start && $this->isTrivia($tokens[$end])) {
            $end--;
        }

        if ($start > $end) {
            return '';
        }

        $slice = array_slice($tokens, $start, $end - $start + 1);
        $sliceCount = count($slice);
        $out = '';

        for ($i = 0; $i < $sliceCount; $i++) {
            $token = $slice[$i];
            if ($this->isTrivia($token)) {
                $out .= $token['text'];

                continue;
            }

            $nextIndex = $this->findNextNonTrivia($slice, $i + 1);
            $prevIndex = $this->findPreviousNonTrivia($slice, $i - 1);

            $isClassBeforeDoubleColon = $nextIndex !== null && $slice[$nextIndex]['id'] === T_DOUBLE_COLON;
            $isClassAfterNew = $prevIndex !== null && $slice[$prevIndex]['id'] === T_NEW;

            if (($isClassBeforeDoubleColon || $isClassAfterNew)
                && in_array($token['id'], [T_STRING, T_NAME_QUALIFIED, T_NAME_RELATIVE], true)) {
                $out .= $this->resolveTypeName($token['text'], $namespace, $imports);

                continue;
            }

            $out .= $token['text'];
        }

        return $out;
    }

    /**
     * @param  array<string, string>  $imports
     */
    private function resolveTypeName(string $name, string $namespace, array $imports): string
    {
        $lower = strtolower($name);
        if (in_array($lower, self::BUILTIN_TYPES, true)) {
            return $lower;
        }

        if (str_starts_with($name, '\\')) {
            return $name;
        }

        if (str_starts_with(strtolower($name), 'namespace\\')) {
            $relative = substr($name, strlen('namespace\\'));

            return $namespace !== '' ? '\\'.$namespace.'\\'.$relative : '\\'.$relative;
        }

        if (str_contains($name, '\\')) {
            [$first, $rest] = explode('\\', $name, 2);
            if (isset($imports[$first])) {
                return '\\'.$imports[$first].'\\'.$rest;
            }

            return $namespace !== '' ? '\\'.$namespace.'\\'.$name : '\\'.$name;
        }

        if (isset($imports[$name])) {
            return '\\'.$imports[$name];
        }

        return $namespace !== '' ? '\\'.$namespace.'\\'.$name : '\\'.$name;
    }

    /**
     * @param  list<array{id: int|string, text: string, offset: int}>  $tokens
     */
    private function hasNonTrivia(array $tokens): bool
    {
        foreach ($tokens as $token) {
            if (! $this->isTrivia($token)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  list<array{id: int|string, text: string, offset: int}>  $tokens
     */
    private function findNextNonTrivia(array $tokens, int $startIndex): ?int
    {
        $count = count($tokens);
        for ($i = $startIndex; $i < $count; $i++) {
            if (! $this->isTrivia($tokens[$i])) {
                return $i;
            }
        }

        return null;
    }

    /**
     * @param  list<array{id: int|string, text: string, offset: int}>  $tokens
     */
    private function findPreviousNonTrivia(array $tokens, int $startIndex): ?int
    {
        for ($i = $startIndex; $i >= 0; $i--) {
            if (! $this->isTrivia($tokens[$i])) {
                return $i;
            }
        }

        return null;
    }

    /**
     * @param  list<array{id: int|string, text: string, offset: int}>  $tokens
     */
    private function findNextTokenWithText(array $tokens, int $startIndex, string $text): ?int
    {
        $count = count($tokens);
        for ($i = $startIndex; $i < $count; $i++) {
            if ($tokens[$i]['text'] === $text) {
                return $i;
            }
        }

        return null;
    }
}
