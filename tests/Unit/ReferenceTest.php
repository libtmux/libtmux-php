<?php

declare(strict_types=1);

namespace LibTmux\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

final class ReferenceTest extends TestCase
{
    public function testSelectionLinksToBothRecoveriesAndItsExecutableExample(): void
    {
        $reference = (string) file_get_contents(dirname(__DIR__, 2) . '/docs/api.md');
        $section = explode('<a id="', explode('<a id="libtmux-query-selection-one"></a>', $reference)[1])[0];
        foreach (['#libtmux-exception-nomatchexception', '#libtmux-exception-multiplematchesexception',
            '#libtmux-query-selection-oneornull', '../examples/select-pane.php'] as $destination) {
            self::assertStringContainsString('](' . $destination . ')', $section);
        }
    }

    public function testReferencesUseTheDeclaringTraitsNamespaceAndImports(): void
    {
        $scratch = self::exporterCopy();
        try {
            mkdir("$scratch/src/DocsFixture");
            $trait = "$scratch/src/DocsFixture/Reads.php";
            $definition = <<<'SOURCE'
                <?php
                namespace LibTmux\DocsFixture;

                use LibTmux\Query\Selection as Chosen;
                use LibTmux\Exception\NoMatchException as EmptySelection;

                /** @internal */
                trait Reads
                {
                    /**
                     * Read {@link Chosen::one()}.
                     * @see self::inspect()
                     * @throws EmptySelection Choose another observation.
                     * @example ../../examples/select-pane.php
                     */
                    public function inspect(): Chosen { throw new EmptySelection(); }
                }
                SOURCE;
            file_put_contents($trait, $definition);
            file_put_contents("$scratch/src/DocProbe.php", <<<'SOURCE'
                <?php
                namespace LibTmux;
                use LibTmux\DocsFixture\Reads;
                use LibTmux\Model\Pane as Chosen;
                final class DocProbe { use Reads; }
                SOURCE);
            $export = new Process([PHP_BINARY, "$scratch/scripts/site/export.php", '--write'], $scratch);
            $export->mustRun();
            $markdown = (string) file_get_contents("$scratch/docs/api.md");
            $method = explode('<a id="', explode('<a id="libtmux-docprobe-inspect"></a>', $markdown)[1])[0];
            foreach (['#libtmux-query-selection-one', '#libtmux-docprobe-inspect', '#libtmux-exception-nomatchexception',
                '../examples/select-pane.php', '../src/DocsFixture/Reads.php#L'] as $expected) {
                self::assertStringContainsString('](' . $expected, $method, $expected);
            }
            foreach ([
                ['Chosen::one()', 'Chosen::absent()', 'Chosen::absent'],
                ['LibTmux\\Query\\Selection as Chosen', 'LibTmux\\Model\\Pane as Chosen', 'Chosen::one'],
                ['../../examples/select-pane.php', '../../examples/moved.php', 'moved.php'],
            ] as [$old, $new, $reason]) {
                file_put_contents($trait, str_replace($old, $new, $definition));
                self::assertNotSame(0, $export->run(), $new);
                self::assertStringContainsString($reason, $export->getErrorOutput() . $export->getOutput());
            }
        } finally {
            (new Process(['rm', '-r', '--', $scratch]))->mustRun();
        }
    }

    public function testPromotedPropertiesUseTheirOwnTextOrTheConstructorParameter(): void
    {
        $scratch = self::exporterCopy();
        try {
            file_put_contents("$scratch/src/DocProbe.php", <<<'SOURCE'
                <?php
                namespace LibTmux;
                final class DocProbe
                {
                    /**
                     * @param array<string, int> $sizes The rows of each window,
                     *     by its ID.
                     * @param string $title The text of the parameter.
                     */
                    public function __construct(public array $sizes, /** The text of the property. */ public string $title, public int $bare = 0) {}
                }
                SOURCE);
            $export = new Process([PHP_BINARY, "$scratch/scripts/site/export.php", '--write'], $scratch);
            $export->mustRun();
            $markdown = (string) file_get_contents("$scratch/docs/api.md");
            foreach (['sizes' => 'The rows of each window, by its ID.', 'title' => 'The text of the property.', 'bare' => ''] as $name => $text) {
                $section = explode("\n```\n", explode("<a id=\"libtmux-docprobe-property-$name\"></a>", $markdown)[1])[1];
                self::assertSame($text, trim(explode('[Declaring type]', $section)[0]), $name);
            }
        } finally {
            (new Process(['rm', '-r', '--', $scratch]))->mustRun();
        }
    }

    /** Copy the exporter and its inputs so that a test can add declarations. */
    private static function exporterCopy(): string
    {
        $root = dirname(__DIR__, 2);
        $scratch = sys_get_temp_dir() . '/libtmux-phpdoc-' . bin2hex(random_bytes(8));
        mkdir($scratch, 0o700);
        (new Process(['cp', '-R', "$root/src", "$root/examples", "$root/docs", $scratch]))->mustRun();
        mkdir("$scratch/scripts/site", recursive: true);
        copy("$root/scripts/site/export.php", "$scratch/scripts/site/export.php");

        return $scratch;
    }
}
