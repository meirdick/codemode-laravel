<?php

declare(strict_types=1);

use CodeMode\Laravel\Bridge\HostBridge;
use CodeMode\Laravel\Bridge\HostTools;
use CodeMode\Laravel\Host;
use CodeMode\ToolDefinition;

it('gives program names over the whole catalog and finds the host tool of a program name', function () {
    $tools = new HostTools(['get-order', 'get_order', 'class', 'admin-only']);

    expect($tools->add('get-order', 'tool A', 'Get one order.', ['type' => 'object', 'properties' => ['id' => ['type' => 'integer']]]))->toBe('get_order_2')
        ->and($tools->add('get_order', 'tool B'))->toBe('get_order')
        ->and($tools->add('class', 'tool C'))->toBe('class_');

    expect(array_map(fn (ToolDefinition $d): string => $d->name, $tools->definitions()))->toBe(['get_order_2', 'get_order', 'class_'])
        ->and($tools->definitions()[0]->description)->toBe('Get one order.')
        ->and($tools->tool('get_order_2'))->toBe('tool A')
        ->and($tools->hostName('get_order_2'))->toBe('get-order')
        ->and($tools->tool('admin_only'))->toBeNull()
        ->and($tools->hostName('admin_only'))->toBeNull();
});

it('refuses a host name that is not in the catalog, or a second add', function () {
    $tools = new HostTools(['a']);
    $tools->add('a', 1);

    expect(fn () => $tools->add('b', 2))->toThrow(InvalidArgumentException::class, 'not in the catalog')
        ->and(fn () => $tools->add('a', 1))->toThrow(InvalidArgumentException::class, 'added before');
});

it('serves a bridge: tools() gives definitions() and invoke() finds the host tool', function () {
    $bridge = new class extends HostBridge
    {
        private HostTools $tools;

        public function __construct()
        {
            $this->tools = new HostTools(['get-order']);
            $this->tools->add('get-order', fn (array $arguments) => ['id' => $arguments['id']], '', ['type' => 'object', 'properties' => ['id' => ['type' => 'integer']], 'required' => ['id']]);
        }

        protected function tools(): array
        {
            return $this->tools->definitions();
        }

        protected function invoke(string $name, array $arguments): mixed
        {
            return ($this->tools->tool($name))($arguments);
        }
    };

    expect(app(Host::class)->execute('return await tools.get_order({ id: 7 })', $bridge)->text)->toBe('{"ok":true,"result":{"id":7},"logs":[],"toolCalls":1}');
});
