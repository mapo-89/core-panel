<?php

declare(strict_types=1);

namespace CorePanel\Support\Mail;

use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Foundation\Application;
use WeakMap;

final class RuntimeMailSettings
{
    /** @var WeakMap<object, array<array-key, mixed>> */
    private WeakMap $contexts;

    public function __construct(private Repository $config, private Application $app, private MailServerSettings $settings)
    {
        $this->contexts = new WeakMap;
    }

    public function begin(object $owner): void
    {
        if (isset($this->contexts[$owner])) {
            return;
        }
        $this->contexts[$owner] = (array) $this->config->get('mail', []);
        try {
            $smtp = $this->settings->smtp();
            if ($smtp !== null) {
                $values = $this->settings->values();
                $this->config->set('mail.driver', null);
                $this->config->set('mail.default', 'core-panel-smtp');
                $this->config->set('mail.mailers.core-panel-smtp', $smtp);
                $this->config->set('mail.from', ['address' => $values['from_address'], 'name' => $values['from_name']]);
            }
            $this->forgetMailers();
        } catch (\Throwable $exception) {
            $this->end($owner);
            throw $exception;
        }
    }

    public function end(object $owner): void
    {
        if (! isset($this->contexts[$owner])) {
            return;
        }
        $this->config->set('mail', $this->contexts[$owner]);
        unset($this->contexts[$owner]);
        $this->forgetMailers();
    }

    public function run(callable $callback): mixed
    {
        $owner = new \stdClass;
        $this->begin($owner);
        try {
            return $callback();
        } finally {
            $this->end($owner);
        }
    }

    private function forgetMailers(): void
    {
        if ($this->app->resolved('mail.manager')) {
            $this->app->make('mail.manager')->forgetMailers();
        }
    }
}
