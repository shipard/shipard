<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Core\Help;

use PHPUnit\Framework\TestCase;
use Shipard\Module\Core\Help\HelpLibrary;
use Shipard\Module\Core\Help\HelpLinks;

/**
 * Odkazy na nápovědu doplňku (#178 U6): stránky s modulem v hlavičce
 * `modules:`, adresa na GitHubu ve větvi `stable`.
 */
class HelpLinksTest extends TestCase
{
	private string $dir;

	protected function setUp(): void
	{
		$this->dir = sys_get_temp_dir() . '/shpd-help-links-' . uniqid();
		mkdir($this->dir . '/budovy', 0755, true);
		$this->page('budovy/smlouvy.md', 'Smlouvy', 'modules: [facility.rooms]');
		$this->page('budovy/nastaveni.md', 'Nastavení budov', 'modules: [facility.rooms, facility.core]');
		$this->page('doklady.md', 'Doklady', null);
	}

	protected function tearDown(): void
	{
		foreach (['budovy/smlouvy.md', 'budovy/nastaveni.md', 'doklady.md'] as $file) {
			@unlink($this->dir . '/' . $file);
		}
		@rmdir($this->dir . '/budovy');
		@rmdir($this->dir);
	}

	private function page(string $path, string $title, ?string $modules): void
	{
		file_put_contents($this->dir . '/' . $path, implode("\n", array_filter([
			'---',
			"title: {$title}",
			'summary: Shrnutí stránky.',
			'keywords: [test]',
			$modules,
			'---',
			'',
			"# {$title}",
			'',
			'Text.',
			'',
		], static fn (?string $line): bool => $line !== null)));
	}

	public function testUrlPointsToTheStableBranchOnGitHub(): void
	{
		$this->assertSame(
			'https://github.com/shipard/shipard/blob/stable/help/budovy/smlouvy.md',
			HelpLinks::url('budovy/smlouvy.md'),
		);
		$this->assertSame(
			'https://github.com/shipard/shipard/blob/stable/help/a%20b/c.md',
			HelpLinks::url('/a b/c.md'),
		);
	}

	public function testPagesOfAModuleAreThoseNamingItInTheHeader(): void
	{
		$links = new HelpLinks(new HelpLibrary($this->dir));

		$this->assertSame([
			['title' => 'Nastavení budov', 'url' => 'https://github.com/shipard/shipard/blob/stable/help/budovy/nastaveni.md'],
			['title' => 'Smlouvy', 'url' => 'https://github.com/shipard/shipard/blob/stable/help/budovy/smlouvy.md'],
		], $links->forModule('facility.rooms'));
		$this->assertSame(
			[['title' => 'Nastavení budov', 'url' => 'https://github.com/shipard/shipard/blob/stable/help/budovy/nastaveni.md']],
			$links->forModule('facility.core'),
		);
		$this->assertSame([], $links->forModule('facility.unknown'));
	}

	public function testRealHelpHasPagesForEveryAddonWithAHeader(): void
	{
		// Nad skutečnou `help/`: každá stránka s hlavičkou `modules:` se
		// u svého modulu najde a odkaz vede na existující soubor.
		$library = HelpLibrary::default();
		$links = new HelpLinks($library);
		$checked = 0;
		foreach ($library->pages() as $page) {
			foreach ($page->modules as $moduleId) {
				$urls = array_column($links->forModule($moduleId), 'url');
				$this->assertContains(HelpLinks::url($page->path), $urls, "{$page->path} → {$moduleId}");
				$checked++;
			}
			$this->assertFileExists(dirname(__DIR__, 5) . '/help/' . $page->path);
		}
		$this->assertGreaterThan(0, $checked, 'help/ nemá žádnou stránku s hlavičkou modules:');
	}
}
