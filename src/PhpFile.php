<?php

declare(strict_types=1);

namespace OpenColibri\Starter\Core;

use PhpParser\Node;
use PhpParser\Node\FunctionLike;
use PhpParser\Node\Stmt\Class_;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\Node\Stmt\Use_;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\CloningVisitor;
use PhpParser\NodeVisitorAbstract;
use PhpParser\ParserFactory;
use PhpParser\PrettyPrinter\Standard;

use function Castor\fs;

/**
 * Changes a PHP file through its syntax tree. Saving keeps the formatting of the code left as it was: only the nodes
 * added or changed are printed again, and the class members it adds are separated by a blank line.
 */
final class PhpFile
{
    /** @internal Marks the Nop statements this class inserts to print a blank line. */
    public const string BLANK_LINE_ATTRIBUTE = 'phpFileBlankLine';

    /** @internal Printed in place of a blank-line Nop, then removed with its indentation. */
    public const string BLANK_LINE_TEXT = '__PHP_FILE_BLANK_LINE__';

    /** @var array<Node\Stmt> */
    private array $ast;

    /** @var array<Node\Stmt> The tree as parsed, compared with $ast to print only what changed. */
    private readonly array $originalAst;

    /** @var list<\PhpParser\Token> */
    private readonly array $tokens;

    public function __construct(
        private string $path,
    ) {
        $parser = (new ParserFactory())->createForNewestSupportedVersion();
        $code = file_get_contents($this->path);

        if (false === $code) {
            throw new \RuntimeException(\sprintf('Unable to read "%s".', $this->path));
        }

        $ast = $parser->parse($code);

        if (null === $ast) {
            throw new \RuntimeException(\sprintf('Unable to parse "%s".', $this->path));
        }

        $this->originalAst = $ast;
        $this->tokens = $parser->getTokens();

        $traverser = new NodeTraverser(new CloningVisitor());
        $this->ast = $traverser->traverse($ast);
    }

    public function save(): void
    {
        $printer = new class extends Standard {
            protected function pStmt_Nop(Node\Stmt\Nop $node): string
            {
                return true === $node->getAttribute(PhpFile::BLANK_LINE_ATTRIBUTE) ? PhpFile::BLANK_LINE_TEXT : '';
            }
        };

        // php-parser cannot empty the implements list in place: it would print the whole class again, dropping the
        // blank lines between its members. Keep the list for printing, then cut the clause from the class header.
        $implementsCut = $this->keepEmptiedImplements();

        $code = $printer->printFormatPreserving($this->ast, $this->originalAst, $this->tokens);

        if (null !== $implementsCut) {
            [$header, $headerWithoutImplements] = $implementsCut;
            $position = strpos($code, $header);

            if (false !== $position) {
                $code = substr_replace($code, $headerWithoutImplements, $position, \strlen($header));
            }

            $class = $this->findClass();

            if (null !== $class) {
                $class->implements = [];
            }
        }

        fs()->dumpFile(
            $this->path,
            preg_replace('/^[ \t]*' . self::BLANK_LINE_TEXT . '$/m', '', $code) ?? $code,
        );
    }

    public function addImport(string $fqcn, ?string $alias = null): static
    {
        $namespace = $this->findNamespace();

        $target = null !== $namespace ? $namespace->stmts : $this->ast;

        if ($this->hasImport($target, $fqcn)) {
            return $this;
        }

        $insertPos = 0;

        foreach ($target as $i => $stmt) {
            if ($stmt instanceof Use_) {
                $insertPos = $i + 1;
            }

            if ($stmt instanceof Class_ || $stmt instanceof Node\Stmt\Enum_) {
                break;
            }
        }

        $useStmt = new Use_([
            new Node\UseItem(new Node\Name($fqcn), $alias),
        ]);

        array_splice($target, $insertPos, 0, [$useStmt]);

        if (null !== $namespace) {
            $namespace->stmts = $target;
        } else {
            $this->ast = $target;
        }

        return $this;
    }

    public function removeImport(string $fqcn): static
    {
        $namespace = $this->findNamespace();

        if (null !== $namespace) {
            foreach ($namespace->stmts as $i => $stmt) {
                if ($stmt instanceof Use_) {
                    foreach ($stmt->uses as $use) {
                        if ($use->name->toString() === $fqcn) {
                            unset($namespace->stmts[$i]);
                            $namespace->stmts = array_values($namespace->stmts);

                            return $this;
                        }
                    }
                }
            }

            return $this;
        }

        foreach ($this->ast as $i => $stmt) {
            if ($stmt instanceof Use_) {
                foreach ($stmt->uses as $use) {
                    if ($use->name->toString() === $fqcn) {
                        unset($this->ast[$i]);
                        $this->ast = array_values($this->ast);

                        return $this;
                    }
                }
            }
        }

        return $this;
    }

    public function addInterface(string $fqcn): static
    {
        $class = $this->findClass();

        if (null === $class) {
            return $this;
        }

        foreach ($class->implements as $impl) {
            if ($this->resolveName($impl) === $fqcn) {
                return $this;
            }
        }

        $interfaceName = $this->referenceName($class, $fqcn);
        $class->implements[] = new Node\Name($interfaceName);

        return $this->addImport($fqcn, $this->aliasOf($fqcn, $interfaceName));
    }

    public function removeInterface(string $fqcn): static
    {
        $class = $this->findClass();

        if (null === $class) {
            return $this;
        }

        foreach ($class->implements as $i => $impl) {
            if ($this->resolveName($impl) === $fqcn) {
                unset($class->implements[$i]);
                $class->implements = array_values($class->implements);

                return $this->removeImport($fqcn);
            }
        }

        return $this;
    }

    public function addTrait(string $fqcn): static
    {
        $class = $this->findClass();

        if (null === $class) {
            return $this;
        }

        foreach ($class->stmts as $stmt) {
            if ($stmt instanceof Node\Stmt\TraitUse) {
                foreach ($stmt->traits as $trait) {
                    if ($this->resolveName($trait) === $fqcn) {
                        return $this;
                    }
                }
            }
        }

        $traitName = $this->referenceName($class, $fqcn);

        $this->insertTraitUse($class, new Node\Stmt\TraitUse([new Node\Name($traitName)]));

        return $this->addImport($fqcn, $this->aliasOf($fqcn, $traitName));
    }

    public function removeTrait(string $fqcn): static
    {
        $class = $this->findClass();

        if (null === $class) {
            return $this;
        }

        foreach ($class->stmts as $i => $stmt) {
            if ($stmt instanceof Node\Stmt\TraitUse) {
                foreach ($stmt->traits as $j => $trait) {
                    if ($this->resolveName($trait) === $fqcn) {
                        unset($stmt->traits[$j]);
                        $stmt->traits = array_values($stmt->traits);

                        if ([] === $stmt->traits) {
                            unset($class->stmts[$i]);
                            $class->stmts = array_values($class->stmts);
                        }

                        return $this->removeImport($fqcn);
                    }
                }
            }
        }

        return $this;
    }

    public function removeConstructor(): static
    {
        $class = $this->findClass();

        if (null === $class) {
            return $this;
        }

        foreach ($class->stmts as $i => $stmt) {
            if ($stmt instanceof ClassMethod && '__construct' === $stmt->name->toString()) {
                unset($class->stmts[$i]);
                $class->stmts = array_values($class->stmts);

                return $this;
            }
        }

        return $this;
    }

    public function addConstructor(string $body): static
    {
        $class = $this->findClass();

        if (null === $class) {
            return $this;
        }

        foreach ($class->stmts as $stmt) {
            if ($stmt instanceof ClassMethod && '__construct' === $stmt->name->toString()) {
                return $this;
            }
        }

        $parser = (new ParserFactory())->createForNewestSupportedVersion();
        $bodyAst = $parser->parse('<?php class __TEMP__ {' . "\n" . $body . "\n" . '}');

        if (null === $bodyAst) {
            return $this;
        }

        if ($bodyAst[0] instanceof Class_) {
            $this->appendMember($class, $bodyAst[0]->stmts[0]);
        }

        return $this;
    }

    public function addClassConstant(string $code): static
    {
        $class = $this->findClass();

        if (null === $class) {
            return $this;
        }

        $parser = (new ParserFactory())->createForNewestSupportedVersion();
        $bodyAst = $parser->parse('<?php class __TEMP__ {' . "\n" . $code . "\n" . '}');

        if (null === $bodyAst || !$bodyAst[0] instanceof Class_) {
            return $this;
        }

        foreach ($bodyAst[0]->stmts as $classConst) {
            if (!$classConst instanceof Node\Stmt\ClassConst) {
                continue;
            }

            $alreadyAdded = false;

            foreach ($classConst->consts as $const) {
                if ($this->hasClassConstant($class, $const->name->toString())) {
                    $alreadyAdded = true;

                    break;
                }
            }

            if ($alreadyAdded) {
                continue;
            }

            $this->appendMember($class, $classConst);
        }

        return $this;
    }

    public function addProperty(string $code): static
    {
        $class = $this->findClass();

        if (null === $class) {
            return $this;
        }

        $parser = (new ParserFactory())->createForNewestSupportedVersion();
        $bodyAst = $parser->parse('<?php class __TEMP__ {' . "\n" . $code . "\n" . '}');

        if (null === $bodyAst || !$bodyAst[0] instanceof Class_) {
            return $this;
        }

        foreach ($bodyAst[0]->stmts as $property) {
            if (!$property instanceof Node\Stmt\Property) {
                continue;
            }

            $name = $property->props[0]->name->toString();

            if ($this->hasProperty($class, $name)) {
                continue;
            }

            $this->appendMember($class, $property);
        }

        return $this;
    }

    public function addAttribute(string $code): static
    {
        $class = $this->findClass();

        if (null === $class) {
            return $this;
        }

        $parser = (new ParserFactory())->createForNewestSupportedVersion();
        $bodyAst = $parser->parse('<?php ' . $code . ' class __TEMP__ {}');

        if (null === $bodyAst || !$bodyAst[0] instanceof Class_) {
            return $this;
        }

        foreach ($bodyAst[0]->attrGroups as $attrGroup) {
            $alreadyAdded = false;

            foreach ($attrGroup->attrs as $attr) {
                if ($this->hasAttribute($class, $attr->name->toString())) {
                    $alreadyAdded = true;

                    break;
                }
            }

            if (!$alreadyAdded) {
                $class->attrGroups[] = $attrGroup;
            }
        }

        return $this;
    }

    public function addMethod(string $code): static
    {
        $class = $this->findClass();

        if (null === $class) {
            return $this;
        }

        $parser = (new ParserFactory())->createForNewestSupportedVersion();
        $bodyAst = $parser->parse('<?php class __TEMP__ {' . "\n" . $code . "\n" . '}');

        if (null === $bodyAst || !$bodyAst[0] instanceof Class_) {
            return $this;
        }

        foreach ($bodyAst[0]->stmts as $method) {
            if (!$method instanceof ClassMethod) {
                continue;
            }

            if ($this->hasMethod($class, $method->name->toString())) {
                continue;
            }

            $this->appendMember($class, $method);
        }

        return $this;
    }

    /**
     * Removes the methods of the class with these names, the ones it does not have are skipped.
     */
    public function removeMethod(string ...$names): static
    {
        $class = $this->findClass();

        if (null === $class) {
            return $this;
        }

        $class->stmts = array_values(array_filter(
            $class->stmts,
            static fn(Node\Stmt $stmt): bool => !$stmt instanceof ClassMethod || !\in_array($stmt->name->toString(), $names, true),
        ));

        return $this;
    }

    public function appendToMethod(
        string $method,
        string $body,
    ): self {
        $target = $this->findMethod($method);

        $stmts = $this->parseStatements($body);

        $target->stmts = [
            ...($target->stmts ?? []),
            ...$stmts,
        ];

        return $this;
    }

    public function replaceMethodBody(
        string $method,
        string $body,
    ): self {
        $target = $this->findFunctionLike($method);

        if ($target instanceof Node\Stmt\Function_ || $target instanceof ClassMethod) {
            $target->stmts = $this->parseStatements($body);
        }

        return $this;
    }

    public function replaceFunctionBody(string $function, string $body): self
    {
        $target = $this->findFunctionLike($function);

        if ($target instanceof Node\Stmt\Function_ || $target instanceof ClassMethod) {
            $target->stmts = $this->parseStatements($body);
        }

        return $this;
    }

    public function findClassConstant(string $name): mixed
    {
        foreach ($this->ast as $node) {
            if (!$node instanceof Node\Stmt\Namespace_) {
                continue;
            }

            foreach ($node->stmts as $stmt) {
                if (!$stmt instanceof Class_) {
                    continue;
                }

                foreach ($stmt->stmts as $classStmt) {
                    if (!$classStmt instanceof Node\Stmt\ClassConst) {
                        continue;
                    }

                    foreach ($classStmt->consts as $const) {
                        if ($const->name->toString() !== $name) {
                            continue;
                        }

                        return $this->normalizeNodeValue($const->value);
                    }
                }
            }
        }

        return null;
    }

    public function findFunction(string $name): Node\Stmt\Function_
    {
        $finder = new NodeFinder();

        $function = $finder->findFirst(
            $this->ast,
            static fn(Node $node): bool => $node instanceof Node\Stmt\Function_
                && $node->name->toString() === $name,
        );

        if (!$function instanceof Node\Stmt\Function_) {
            throw new \RuntimeException(\sprintf('Method "%s" not found.', $name));
        }

        return $function;
    }

    public function findMethod(string $name): ClassMethod
    {
        $finder = new NodeFinder();

        $method = $finder->findFirst(
            $this->ast,
            static fn(Node $node): bool => $node instanceof ClassMethod
                && $node->name->toString() === $name,
        );

        if (!$method instanceof ClassMethod) {
            throw new \RuntimeException(\sprintf('Method "%s" not found.', $name));
        }

        return $method;
    }

    private function normalizeNodeValue(Node\Expr $node): mixed
    {
        return match (true) {
            $node instanceof Node\Scalar\String_ => $node->value,

            $node instanceof Node\Scalar\Int_ => $node->value,

            $node instanceof Node\Scalar\Float_ => $node->value,

            $node instanceof Node\Expr\ConstFetch => match ($node->name->toLowerString()) {
                'true' => true,
                'false' => false,
                'null' => null,
                default => null,
            },

            $node instanceof Node\Expr\Array_ => $this->normalizeArrayValue($node),

            default => null,
        };
    }

    private function normalizeArrayValue(Node\Expr\Array_ $node): array
    {
        $result = [];

        foreach ($node->items as $item) {
            $key = $item->key;

            if (null === $key) {
                $result[] = $this->normalizeNodeValue($item->value);

                continue;
            }

            $result[$this->normalizeNodeValue($key)] = $this->normalizeNodeValue($item->value);
        }

        return $result;
    }

    /** @return array<Node\Stmt> */
    private function parseStatements(string $code): array
    {
        $parser = (new ParserFactory())->createForNewestSupportedVersion();

        $stmts = $parser->parse('<?php ' . $code);

        if (null === $stmts) {
            throw new \RuntimeException('Unable to parse code.');
        }

        return $stmts;
    }

    /**
     * Adds a member at the end of the class, after a blank line when the class already has members.
     */
    private function appendMember(Class_ $class, Node\Stmt $member): void
    {
        if ([] !== $class->stmts) {
            $class->stmts[] = $this->blankLine();
        }

        $class->stmts[] = $member;
    }

    /**
     * Adds a trait use after the ones of the class, or first with a blank line before the other members.
     */
    private function insertTraitUse(Class_ $class, Node\Stmt\TraitUse $traitUse): void
    {
        $position = null;

        foreach ($class->stmts as $i => $stmt) {
            if ($stmt instanceof Node\Stmt\TraitUse) {
                $position = $i + 1;
            }
        }

        if (null !== $position) {
            array_splice($class->stmts, $position, 0, [$traitUse]);

            return;
        }

        array_unshift($class->stmts, ...([] === $class->stmts ? [$traitUse] : [$traitUse, $this->blankLine()]));
    }

    /**
     * When the class had interfaces and has none left, puts them back in the tree for printing.
     *
     * @return array{string, string}|null The class header as written, and the same header without the implements clause
     */
    private function keepEmptiedImplements(): ?array
    {
        $class = $this->findClass();
        $originalClass = (new NodeFinder())->findFirstInstanceOf($this->originalAst, Class_::class);

        if (null === $class || !$originalClass instanceof Class_ || [] !== $class->implements || [] === $originalClass->implements) {
            return null;
        }

        $implementsStart = $originalClass->implements[0]->getStartTokenPos();
        $implementsEnd = $originalClass->implements[\count($originalClass->implements) - 1]->getEndTokenPos();
        $classKeyword = $implementsStart;

        while ($classKeyword > 0 && \T_CLASS !== $this->tokens[$classKeyword]->id) {
            --$classKeyword;
        }

        $clauseStart = $implementsStart - 1;

        while ($clauseStart > $classKeyword && \T_IMPLEMENTS !== $this->tokens[$clauseStart]->id) {
            --$clauseStart;
        }

        while ($clauseStart > $classKeyword && \T_WHITESPACE === $this->tokens[$clauseStart - 1]->id) {
            --$clauseStart;
        }

        $class->implements = array_map(
            static function (Node\Name $name): Node\Name {
                $clone = clone $name;
                $clone->setAttribute('origNode', $name);

                return $clone;
            },
            $originalClass->implements,
        );

        return [
            $this->tokenCode($classKeyword, $implementsEnd),
            $this->tokenCode($classKeyword, $clauseStart - 1),
        ];
    }

    private function tokenCode(int $from, int $to): string
    {
        $code = '';

        for ($i = $from; $i <= $to; ++$i) {
            $code .= $this->tokens[$i]->text;
        }

        return $code;
    }

    private function blankLine(): Node\Stmt\Nop
    {
        return new Node\Stmt\Nop([self::BLANK_LINE_ATTRIBUTE => true]);
    }

    private function findClass(): ?Class_
    {
        $visitor = new class extends NodeVisitorAbstract {
            public ?Class_ $classNode = null;

            public function enterNode(Node $node): mixed
            {
                if ($node instanceof Class_) {
                    $this->classNode = $node;
                }

                return null;
            }
        };

        $traverser = new NodeTraverser();
        $traverser->addVisitor($visitor);
        $traverser->traverse($this->ast);

        return $visitor->classNode;
    }

    /**
     * @return array<string, string> the classes the file imports, by the name it gives them
     */
    private function imports(): array
    {
        $namespace = $this->findNamespace();
        $imports = [];

        foreach (null !== $namespace ? $namespace->stmts : $this->ast as $stmt) {
            if ($stmt instanceof Use_ && Use_::TYPE_NORMAL === $stmt->type) {
                foreach ($stmt->uses as $use) {
                    $imports[strtolower($use->getAlias()->toString())] = $use->name->toString();
                }
            }
        }

        return $imports;
    }

    /**
     * The class a name of the file refers to, through the imports and the namespace.
     */
    private function resolveName(Node\Name $name): string
    {
        if ($name->isFullyQualified()) {
            return $name->toString();
        }

        $imports = $this->imports();
        $first = strtolower($name->getFirst());

        if (isset($imports[$first])) {
            return $imports[$first] . (1 === \count($name->getParts()) ? '' : '\\' . $name->slice(1)?->toString());
        }

        $namespace = $this->findNamespace()?->name?->toString();

        return null !== $namespace ? $namespace . '\\' . $name->toString() : $name->toString();
    }

    /**
     * The name the class gets in the file: the one it is imported with, its own short name when the file does not use
     * it for another class, or else an alias prefixed with its package ("Sylius\ProductBundlePlugin\Entity\ProductInterface"
     * becomes "ProductBundleProductInterface" when the file imports another "ProductInterface").
     */
    private function referenceName(Class_ $class, string $fqcn): string
    {
        foreach ($this->findNamespace()?->stmts ?? $this->ast as $stmt) {
            if ($stmt instanceof Use_ && Use_::TYPE_NORMAL === $stmt->type) {
                foreach ($stmt->uses as $use) {
                    if ($use->name->toString() === $fqcn) {
                        return $use->getAlias()->toString();
                    }
                }
            }
        }

        $imports = $this->imports();

        $parts = explode('\\', $fqcn);
        $shortName = end($parts);
        $taken = static fn(string $name): bool => isset($imports[strtolower($name)])
            || strtolower($name) === strtolower((string) $class->name?->toString());

        if (!$taken($shortName)) {
            return $shortName;
        }

        $prefix = preg_replace('/Plugin$/', '', $parts[1] ?? $parts[0]) ?? '';
        $alias = $prefix . $shortName;

        for ($i = 2; $taken($alias); ++$i) {
            $alias = $prefix . $shortName . $i;
        }

        return $alias;
    }

    /**
     * The alias of the import of a class referred to by this name, or null when the name is its own short name.
     */
    private function aliasOf(string $fqcn, string $name): ?string
    {
        $parts = explode('\\', $fqcn);

        return end($parts) === $name ? null : $name;
    }

    private function findNamespace(): ?Node\Stmt\Namespace_
    {
        foreach ($this->ast as $stmt) {
            if ($stmt instanceof Node\Stmt\Namespace_) {
                return $stmt;
            }
        }

        return null;
    }

    private function findFunctionLike(string $name): FunctionLike
    {
        $finder = new NodeFinder();

        $node = $finder->findFirst(
            $this->ast,
            static fn(Node $node): bool => (
                $node instanceof Node\Stmt\Function_
                || $node instanceof ClassMethod
            ) && $name === $node->name->toString(),
        );

        if (!$node instanceof FunctionLike) {
            throw new \RuntimeException(\sprintf('Function "%s" not found.', $name));
        }

        return $node;
    }

    /** @param array<Node\Stmt> $stmts */
    private function hasImport(array $stmts, string $fqcn): bool
    {
        foreach ($stmts as $stmt) {
            if ($stmt instanceof Use_) {
                foreach ($stmt->uses as $use) {
                    if ($use->name->toString() === $fqcn) {
                        return true;
                    }
                }
            }
        }

        return false;
    }

    private function hasMethod(Class_ $class, string $name): bool
    {
        foreach ($class->stmts as $stmt) {
            if ($stmt instanceof ClassMethod && $stmt->name->toString() === $name) {
                return true;
            }
        }

        return false;
    }

    private function hasClassConstant(Class_ $class, string $name): bool
    {
        foreach ($class->stmts as $stmt) {
            if ($stmt instanceof Node\Stmt\ClassConst) {
                foreach ($stmt->consts as $const) {
                    if ($const->name->toString() === $name) {
                        return true;
                    }
                }
            }
        }

        return false;
    }

    private function hasProperty(Class_ $class, string $name): bool
    {
        foreach ($class->stmts as $stmt) {
            if ($stmt instanceof Node\Stmt\Property) {
                foreach ($stmt->props as $prop) {
                    if ($prop->name->toString() === $name) {
                        return true;
                    }
                }
            }
        }

        return false;
    }

    private function hasAttribute(Class_ $class, string $name): bool
    {
        foreach ($class->attrGroups as $attrGroup) {
            foreach ($attrGroup->attrs as $attr) {
                if ($attr->name->toString() === $name) {
                    return true;
                }
            }
        }

        return false;
    }
}
