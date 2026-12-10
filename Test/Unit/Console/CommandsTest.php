<?php
declare(strict_types=1);

namespace Storeframe\Rustprism\Test\Unit\Console;

use PHPUnit\Framework\TestCase;
use Storeframe\Rustprism\Console\Command\Convert;
use Storeframe\Rustprism\Console\Command\Status;
use Storeframe\Rustprism\Model\Binary;
use Storeframe\Rustprism\Model\Copy\Run;
use Storeframe\Rustprism\Model\Copy\Settings;
use Storeframe\Rustprism\Model\Copy\Walker;
use Storeframe\Rustprism\Model\Image\Gate;
use Storeframe\Rustprism\Model\Readiness;
use Storeframe\Rustprism\Test\Unit\Fixture\Kit;
use Storeframe\Rustprism\Test\Unit\Fixture\Shop;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * What `rustprism:status` and `rustprism:convert` print, their exit codes, and that they end cleanly
 * whatever goes wrong.
 */
class CommandsTest extends TestCase
{
    /**
     * @var Kit
     */
    private Kit $kit;

    protected function setUp(): void
    {
        $this->kit = new Kit();
    }

    protected function tearDown(): void
    {
        $this->kit->sandbox->remove();
    }

    /**
     * @param array<string, mixed> $settings
     * @param string $adapter the configured image adapter
     * @return CommandTester
     */
    private function showStatus(array $settings = [], string $adapter = 'GD2'): CommandTester
    {
        $readiness = new Readiness(
            Shop::config($settings),
            $this->kit->binary,
            $this->kit->sandbox->mediaFilesystem()
        );
        $tester = new CommandTester(new Status(
            $readiness,
            $this->kit->binary,
            Shop::settings($settings),
            $this->kit->walker,
            $this->kit->run($settings),
            Shop::gate($readiness, $settings),
            Shop::adapterConfig($adapter)
        ));
        $tester->execute([]);
        return $tester;
    }

    /**
     * @param array<string, mixed> $options
     * @param array<string, mixed> $settings
     * @param int $verbosity
     * @return CommandTester
     */
    private function runConvert(
        array $options = [],
        array $settings = [],
        int $verbosity = OutputInterface::VERBOSITY_NORMAL
    ): CommandTester {
        $tester = new CommandTester(new Convert($this->kit->run($settings)));
        $tester->execute($options, ['verbosity' => $verbosity]);
        return $tester;
    }

    public function testTheStatusShowsTheChecksTheSettingsTheNumbersAndTheLastRun(): void
    {
        $this->kit->picture('wysiwyg/a.jpg', Kit::MTIME, str_repeat('o', 1048576));
        $this->kit->picture('wysiwyg/b.jpg', Kit::MTIME, str_repeat('o', 524288));
        $this->kit->picture('wysiwyg/notsmaller.png', Kit::MTIME, str_repeat('o', 524288));
        $this->kit->picture('wysiwyg/later.jpg');
        $this->kit->run()->execute(0.0, null, 'wysiwyg/notsmaller.png');
        $this->kit->writeCopy('wysiwyg/a.jpg', 'webp', str_repeat('c', 419431));
        $this->kit->writeCopy('wysiwyg/b.jpg', 'webp', str_repeat('c', 104858));

        $tester = $this->showStatus();

        $this->assertSame(implode("\n", [
            'binary:        ' . $this->kit->binary->path(),
            'version:       rustprism 0.5.1 (accepted: rustprism 0.5.1)',
            'binary check:  ok',
            'storage:       ok',
            'compression:   on (rustprism/compression/enabled), formats: webp',
            'conversion:    READY: a background job makes copies every five minutes',
            'page output:   on (rustprism/output/enabled, as set for the default store)',
            'resize:        OFF: Magento draws resized pictures (rustprism/resize/enabled)',
            'pictures:      4 (2.0 MB)',
            'webp:          2 copies (1.5 MB of originals as 0.5 MB), 1 markers, 1 waiting',
            'last run:      ' . gmdate('c', 2_000_000) . ': 1 pictures seen, 0 converted (0.0 MB of originals as 0.0 MB), '
            . '1 skipped, 0 failed (1 not_smaller), 0 copies of removed originals removed, ',
        ]), substr($tester->getDisplay(), 0, (int) strrpos($tester->getDisplay(), ', ') + 2));
        $this->assertStringEndsWith("s in the program; the walk is through\n", $tester->getDisplay());
        $this->assertSame(0, $tester->getStatusCode());
    }

    public function testEveryConfiguredFormatHasItsLine(): void
    {
        $display = $this->showStatus([Settings::XML_PATH_FORMATS => 'avif,webp'])->getDisplay();

        $this->assertStringContainsString("formats: avif, webp\n", $display);
        $this->assertStringContainsString("pictures:      0 (0.0 MB)\navif:          0 copies", $display);
        $this->assertStringContainsString(
            "\nwebp:          0 copies (0.0 MB of originals as 0.0 MB), 0 markers, 0 waiting\n",
            $display
        );
        $this->assertStringContainsString("last run:      none recorded\n", $display);
    }

    public function testTheResizePartSaysThatItIsReadyOrWhyMagentoDraws(): void
    {
        $on = [Gate::XML_PATH_ENABLED => '1'];

        $this->assertStringContainsString(
            "\nresize:        READY: the program draws resized JPEG and PNG pictures\n",
            $this->showStatus($on)->getDisplay()
        );

        unlink($this->kit->binary->path());
        $this->kit->binary = $this->kit->sandbox->binaryWithoutFile();
        $this->assertStringContainsString(
            "\nresize:        NOT READY: Magento draws resized pictures: binary missing: ",
            $this->showStatus($on + [Settings::XML_PATH_ENABLED => '0'])->getDisplay()
        );
    }

    public function testWithAnotherImageAdapterTheResizeLineNamesWhoDrawsWhatTheProgramLeaves(): void
    {
        $on = [Gate::XML_PATH_ENABLED => '1'];

        $other = $this->showStatus($on, 'IMAGEMAGICK');
        $this->assertStringContainsString(
            "\nresize:        READY: the program draws resized JPEG and PNG pictures; "
            . "what it leaves is drawn by the configured adapter (IMAGEMAGICK)\n",
            $other->getDisplay()
        );
        $this->assertSame(0, $other->getStatusCode());

        $this->assertStringContainsString(
            "\nresize:        OFF: Magento draws resized pictures (rustprism/resize/enabled)\n",
            $this->showStatus([Gate::XML_PATH_ENABLED => '0'], 'IMAGEMAGICK')->getDisplay(),
            'switched off, the adapter is not named'
        );
        unlink($this->kit->binary->path());
        $this->kit->binary = $this->kit->sandbox->binaryWithoutFile();
        $this->assertStringContainsString(
            "\nresize:        NOT READY: Magento draws resized pictures: binary missing: ",
            $this->showStatus($on + [Settings::XML_PATH_ENABLED => '0'], 'IMAGEMAGICK')->getDisplay()
        );
    }

    public function testSwitchedOffIsShownAndIsNoFailureEvenWithoutABinary(): void
    {
        unlink($this->kit->binary->path());

        $tester = $this->showStatus([Settings::XML_PATH_ENABLED => '0', Settings::XML_PATH_OUTPUT_ENABLED => '0']);

        $this->assertStringContainsString(
            "version:       unavailable (accepted: rustprism 0.5.1)\n",
            $tester->getDisplay()
        );
        $this->assertStringContainsString("binary check:  binary missing: ", $tester->getDisplay());
        $this->assertStringContainsString(
            "compression:   off (rustprism/compression/enabled), formats: webp\n",
            $tester->getDisplay()
        );
        $this->assertStringContainsString("conversion:    OFF: no copies are made\n", $tester->getDisplay());
        $this->assertStringContainsString("page output:   off (", $tester->getDisplay());
        $this->assertSame(0, $tester->getStatusCode());
    }

    public function testAFailedCheckWhileSwitchedOnIsAFailure(): void
    {
        file_put_contents($this->kit->binary->path() . '.sha256', str_repeat('0', 64) . "\n");
        $tester = $this->showStatus();
        $this->assertStringContainsString(
            "conversion:    NOT READY: binary sha256 differs from bin/rustprism-x86_64.sha256\n",
            $tester->getDisplay()
        );
        $this->assertSame(1, $tester->getStatusCode());

        $tester = $this->showStatus(['system/media_storage_configuration/media_storage' => '1']);
        $this->assertStringContainsString(
            "storage:       media files are kept in the database\n",
            $tester->getDisplay()
        );
        $this->assertStringNotContainsString('pictures:', $tester->getDisplay(), 'nothing is counted on other storage');
        $this->assertSame(1, $tester->getStatusCode());

        $tester = $this->showStatus([Settings::XML_PATH_FORMATS => '']);
        $this->assertStringContainsString(
            "formats: none\nconversion:    NOT READY: no format is chosen\n",
            $tester->getDisplay()
        );
        $this->assertSame(1, $tester->getStatusCode());
    }

    public function testAStatusThatCannotBeReadEndsCleanly(): void
    {
        $failing = $this->createStub(Binary::class);
        $failing->method('path')->willThrowException(new \Error('Call to undefined function proc_open()'));
        $tester = new CommandTester(new Status(
            $this->createStub(Readiness::class),
            $failing,
            Shop::settings(),
            $this->createStub(Walker::class),
            $this->createStub(Run::class),
            $this->createStub(Gate::class),
            Shop::adapterConfig()
        ));

        $tester->execute([]);

        $this->assertSame(
            "status:        unavailable: Call to undefined function proc_open()\n",
            $tester->getDisplay()
        );
        $this->assertSame(1, $tester->getStatusCode());
    }

    public function testConvertWalksTheMediaDirectoryAndSaysWhatItDid(): void
    {
        $this->kit->picture('wysiwyg/a.jpg');
        $this->kit->picture('wysiwyg/refuse-orientation.jpg');
        $this->kit->writeCopy('wysiwyg/gone.jpg');

        $tester = $this->runConvert();

        $this->assertMatchesRegularExpression(
            '/^2 pictures seen, 1 converted \(0\.0 MB of originals as 0\.0 MB\), 1 skipped, 0 failed \(1 orientation\), '
            . '1 copies of removed originals removed, \d+\.\d\d s in the program; the walk is through\n$/',
            $tester->getDisplay()
        );
        $this->assertSame(0, $tester->getStatusCode());
        $this->assertSame('copy', $this->kit->state('wysiwyg/a.jpg'));
    }

    public function testConvertTakesAPathAFormatAndABudget(): void
    {
        $this->kit->picture('wysiwyg/a.jpg');
        $this->kit->picture('catalog/product/b.jpg');

        $tester = $this->runConvert(['--path' => 'catalog', '--format' => 'avif', '--budget' => '30']);

        $this->assertStringStartsWith('1 pictures seen, 1 converted', $tester->getDisplay());
        $this->assertSame('copy', $this->kit->state('catalog/product/b.jpg', 'avif'));
        $this->assertSame('none', $this->kit->state('catalog/product/b.jpg', 'webp'));
        $this->assertSame('none', $this->kit->state('wysiwyg/a.jpg', 'avif'));
    }

    public function testConvertSaysWhereTheNextRunGoesOn(): void
    {
        for ($n = 0; $n < 20; $n++) {
            $this->kit->picture(sprintf('wysiwyg/p%02d.jpg', $n));
        }
        $this->kit->clock->step = 6.0;

        $tester = $this->runConvert(['--budget' => '10'], [], OutputInterface::VERBOSITY_VERBOSE);

        $this->assertStringStartsWith(
            "... 8 converted, 0 skipped, 0 failed\n16 pictures seen, 8 converted",
            $tester->getDisplay()
        );
        $this->assertStringEndsWith(
            "; the time budget ended, the next run goes on behind wysiwyg/p07.jpg\n",
            $tester->getDisplay()
        );
        $this->assertSame(0, $tester->getStatusCode());
    }

    public function testConvertRefusesOptionsThatMakeNoSense(): void
    {
        $this->kit->picture('wysiwyg/a.jpg');
        foreach ([
            [['--format' => 'jxl'], "unknown format \"jxl\": avif or webp\n"],
            [['--budget' => 'soon'], "the budget is a number of seconds, 0 or more\n"],
            [['--budget' => '-1'], "the budget is a number of seconds, 0 or more\n"],
        ] as [$options, $message]) {
            $tester = $this->runConvert($options);

            $this->assertSame($message, $tester->getDisplay());
            $this->assertSame(1, $tester->getStatusCode());
        }
        $this->assertSame(0, $this->kit->sandbox->binaryRuns());
    }

    public function testConvertDoesNothingAndSaysWhyWhenItCannotWork(): void
    {
        $this->kit->picture('wysiwyg/a.jpg');

        $off = $this->runConvert([], [Settings::XML_PATH_ENABLED => '0']);
        $this->assertSame("nothing done: making copies is switched off\n", $off->getDisplay());
        $this->assertSame(1, $off->getStatusCode());

        $this->kit->locks->held[Run::LOCK] = true;
        $locked = $this->runConvert();
        $this->assertSame("nothing done: another run is at work\n", $locked->getDisplay());
        $this->assertSame(1, $locked->getStatusCode());
        unset($this->kit->locks->held[Run::LOCK]);

        unlink($this->kit->binary->path());
        $this->kit->binary = $this->kit->sandbox->binaryWithoutFile();
        $missing = $this->runConvert();
        $this->assertStringStartsWith('nothing done: binary missing: ', $missing->getDisplay());
        $this->assertSame(1, $missing->getStatusCode());
        $this->assertSame('none', $this->kit->state('wysiwyg/a.jpg'));
    }

    public function testAProgramThatStopsWorkingIsSaidAndIsAFailure(): void
    {
        $this->kit->picture('wysiwyg/a.jpg');
        $this->kit->sandbox->binaryMode('exit2');

        $tester = $this->runConvert();

        $this->assertStringContainsString('; stopped: the program refused the job list: ', $tester->getDisplay());
        $this->assertSame(1, $tester->getStatusCode());
    }

    public function testAConvertThatThrowsEndsCleanly(): void
    {
        $run = $this->createStub(Run::class);
        $run->method('execute')->willThrowException(new \RuntimeException('the lock table is gone'));
        $tester = new CommandTester(new Convert($run));

        $tester->execute([]);

        $this->assertSame("rustprism:convert could not run: the lock table is gone\n", $tester->getDisplay());
        $this->assertSame(1, $tester->getStatusCode());
    }

    public function testTheCommandsAreNamedAndWired(): void
    {
        $di = (string) file_get_contents(dirname(__DIR__, 3) . '/etc/di.xml');

        $this->assertSame('rustprism:status', (new Status(
            $this->createStub(Readiness::class),
            $this->createStub(Binary::class),
            Shop::settings(),
            $this->createStub(Walker::class),
            $this->createStub(Run::class),
            $this->createStub(Gate::class),
            Shop::adapterConfig()
        ))->getName());
        $this->assertSame('rustprism:convert', (new Convert($this->createStub(Run::class)))->getName());
        $this->assertStringContainsString('>' . Status::class . '</item>', $di);
        $this->assertStringContainsString('>' . Convert::class . '</item>', $di);
    }
}
