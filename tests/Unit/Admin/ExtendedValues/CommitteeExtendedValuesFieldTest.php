<?php

declare(strict_types=1);

namespace Amber\Tests\Unit\Admin\ExtendedValues;

use Amber\Admin\ExtendedValues\CommitteeExtendedValuesField;
use BleedingDeacons\WpMocks\WpState;
use Unity\Committees\Interfaces\Committee;
use Unity\Core\Interfaces\Configuration;
use Unity\Testing\Doubles\CommitteeStub;
use Unity\Testing\Doubles\InMemoryCommitteeRepository;
use WP_Term;

/*
 * Tests for the "Extended values" row on the committee edit screen.
 */

covers(CommitteeExtendedValuesField::class);

beforeEach(function () {
    $config = $this->createMock(Configuration::class);
    $config->method('getConfig')->willReturnCallback(
        static fn (string $key): array => $key === Committee::class ? ['TAXONOMY' => 'committee'] : []
    );

    $this->field = new CommitteeExtendedValuesField($config, new InMemoryCommitteeRepository([
        new CommitteeStub(id: 5, slug: 'telephones', extendedValues: ['Zeta' => 'z', 'Alpha' => '<b>a</b>']),
        new CommitteeStub(id: 6, slug: 'public-information'),
    ]));

    $this->render = function (int $id): string {
        ob_start();
        $this->field->render(new WP_Term(['term_id' => $id, 'taxonomy' => 'committee']));

        return (string) ob_get_clean();
    };
});

it('hooks the committee taxonomy\'s edit form', function () {
    expect(has_action('committee_edit_form_fields', [$this->field, 'render']))->not->toBeFalse();
});

it('hooks nothing when no committee taxonomy is configured', function () {
    $config = $this->createMock(Configuration::class);
    $config->method('getConfig')->willReturn([]);

    $field = new CommitteeExtendedValuesField($config, new InMemoryCommitteeRepository([]));

    expect(has_action('_edit_form_fields', [$field, 'render']))->toBeFalse();
});

it('lists the committee\'s values as a form row, sorted and escaped', function () {
    $html = ($this->render)(5);

    expect($html)->toStartWith('<tr class="form-field">')
        ->and($html)->toContain('Extended values')
        ->and(strpos($html, 'Alpha'))->toBeLessThan(strpos($html, 'Zeta'))
        ->and($html)->not->toContain('<b>a</b>')
        ->and($html)->toContain('&lt;b&gt;a&lt;/b&gt;');
});

it('says so when the committee has none', function () {
    expect(($this->render)(6))->toContain('No extended values.');
});

it('shows nothing to someone who cannot edit the committee', function () {
    WpState::$deniedCaps = ['edit_term'];

    expect(($this->render)(5))->toBe('');
});
