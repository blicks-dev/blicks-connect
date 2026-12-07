<?php
/**
 * Listing templates and template parts, with and without a kind.
 *
 * @package BlicksConnect
 */

declare(strict_types=1);

namespace BlicksConnect\Tests\Unit;

use BlicksConnect\Abilities\Design;
use BlicksConnect\Abilities\Registry;
use PHPUnit\Framework\TestCase;

final class DesignListPartsTest extends TestCase {

	/** @var list<string> Routes the fake REST fetch was asked for. */
	private array $fetched = [];

	public function test_without_a_kind_it_lists_both(): void {
		$result = Design::listFrom( [], $this->fetch() );

		$this->assertSame( [ '/wp/v2/templates', '/wp/v2/template-parts' ], $this->fetched );
		$this->assertSame( [ 'template', 'template', 'template-part' ], array_column( $result['items'], 'kind' ) );
	}

	public function test_template_lists_only_templates(): void {
		$result = Design::listFrom( [ 'kind' => 'template' ], $this->fetch() );

		$this->assertSame( [ '/wp/v2/templates' ], $this->fetched );
		$this->assertSame( [ 'theme//index', 'theme//single' ], array_column( $result['items'], 'id' ) );
		$this->assertSame( [ 'template', 'template' ], array_column( $result['items'], 'kind' ) );
	}

	public function test_template_part_lists_only_parts(): void {
		$result = Design::listFrom( [ 'kind' => 'template-part' ], $this->fetch() );

		$this->assertSame( [ '/wp/v2/template-parts' ], $this->fetched );
		$this->assertSame(
			[
				[
					'id'      => 'theme//header',
					'postId'  => 12,
					'kind'    => 'template-part',
					'slug'    => 'header',
					'title'   => 'Header',
					'area'    => 'header',
					'changed' => true,
				],
			],
			$result['items']
		);
	}

	/**
	 * The crash: core's validator indexes `properties` as an array, so a stdClass there was a
	 * fatal error as soon as a caller sent any argument.
	 */
	public function test_no_ability_schema_holds_properties_as_an_object(): void {
		Design::define();
		Registry::define(
			'test-no-input',
			[
				'label'       => 'Test',
				'description' => 'Test',
				'area'        => '',
				'level'       => '',
				'run'         => static fn (): array => [],
			]
		);

		$definitions = ( new \ReflectionProperty( Registry::class, 'definitions' ) )->getValue();

		$this->assertArrayNotHasKey( 'properties', $definitions[ Registry::PREFIX . 'test-no-input' ]['input'] );
		$this->assertSame(
			[ 'template', 'template-part' ],
			$definitions[ Registry::PREFIX . 'design-list-parts' ]['input']['properties']['kind']['enum']
		);

		foreach ( $definitions as $name => $definition ) {
			$this->assertNotInstanceOf( \stdClass::class, $definition['input']['properties'] ?? null, $name );
		}
	}

	private function fetch(): callable {
		$this->fetched = [];

		return function ( string $route ): array {
			$this->fetched[] = $route;

			return [
				'/wp/v2/templates'      => [
					[
						'id'     => 'theme//index',
						'slug'   => 'index',
						'title'  => [ 'rendered' => 'Index' ],
						'source' => 'theme',
					],
					[
						'id'     => 'theme//single',
						'slug'   => 'single',
						'title'  => [ 'rendered' => 'Single' ],
						'source' => 'theme',
					],
				],
				'/wp/v2/template-parts' => [
					[
						'id'     => 'theme//header',
						'wp_id'  => 12,
						'slug'   => 'header',
						'title'  => [ 'rendered' => 'Header' ],
						'area'   => 'header',
						'source' => 'custom',
					],
				],
			][ $route ];
		};
	}
}
