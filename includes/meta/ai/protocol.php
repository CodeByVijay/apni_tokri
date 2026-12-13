<?php

declare(strict_types=1);

/** The worker owns tool routing. Adapters translate only protocol messages and responses. */
abstract class MarketingAiProtocol
{
    public static function for(string $protocol): self
    {
        return match ($protocol) {
            'anthropic_messages' => new MarketingAiAnthropic(),
            'openai_chat' => new MarketingAiOpenAi(),
            default => throw new MarketingAiFailure('unsupported_protocol'),
        };
    }

    abstract public function headers(array $provider, string $key): array;
    abstract public function request(array $model, string $system, array $turns, array $tools, ?array $schema): array;
    abstract public function response(array $raw): array;

    public static function token($value): ?int
    {
        return is_int($value) && $value >= 0 && $value <= 20000000 ? $value : null;
    }

    public static function visionImage(): string
    {
        $chunk = static fn (string $type, string $data): string => pack('N',strlen($data)) . $type . $data . pack('N',crc32($type . $data));
        $pixels = str_repeat("\x00" . str_repeat("\xff\x00\x00",16),16);
        return base64_encode("\x89PNG\r\n\x1a\n" . $chunk('IHDR',pack('NNCCCCC',16,16,8,2,0,0,0)) .
            $chunk('IDAT',gzcompress($pixels)) . $chunk('IEND',''));
    }

    protected static function calls(array $list): array
    {
        $calls = [];
        if (count($list) > 12) {
            throw new MarketingAiFailure('invalid_response');
        }
        foreach ($list as $call) {
            if (!is_string($call['id'] ?? null) || !preg_match('/^[A-Za-z0-9_.:-]{1,120}$/D',$call['id']) ||
                !is_string($call['name'] ?? null) || !preg_match('/^[A-Za-z0-9_]{1,64}$/D',$call['name']) ||
                isset($calls[$call['id']])) {
                throw new MarketingAiFailure('invalid_response');
            }
            $calls[$call['id']] = $call;
        }
        return array_values($calls);
    }
}

final class MarketingAiAnthropic extends MarketingAiProtocol
{
    public function headers(array $provider, string $key): array
    {
        return ['Accept: application/json','Content-Type: application/json','anthropic-version: ' . $provider['api_version'],
            $provider['auth_style'] === 'key' ? 'x-api-key: ' . $key : 'Authorization: Bearer ' . $key];
    }

    public function request(array $model, string $system, array $turns, array $tools, ?array $schema): array
    {
        $options = $model['config'];
        $messages = [];
        foreach ($turns as $turn) {
            if ($turn['role'] === 'tools') {
                $messages[] = ['role'=>'user','content'=>array_map(static fn (array $result): array =>
                    ['type'=>'tool_result','tool_use_id'=>$result['id'],'content'=>$result['content'],'is_error'=>$result['error']],$turn['results'])];
            } elseif (isset($turn['image'])) {
                $messages[] = ['role'=>'user','content'=>[
                    ['type'=>'image','source'=>['type'=>'base64','media_type'=>'image/png','data'=>$turn['image']]],
                    ['type'=>'text','text'=>$turn['text']],
                ]];
            } else {
                $messages[] = ['role'=>$turn['role'],'content'=>$turn['blocks'] ?? $turn['text']];
            }
        }
        $data = ['model'=>$model['identifier'],'system'=>$system,'messages'=>$messages,'max_tokens'=>$options['max_output_tokens']];
        if ($options['temperature'] !== null) {
            $data['temperature'] = $options['temperature'];
        }
        if ($options['reasoning'] === 'adaptive') {
            $data['thinking'] = ['type'=>'adaptive'];
        } elseif ($options['reasoning'] === 'budget') {
            $data['thinking'] = ['type'=>'enabled','budget_tokens'=>$options['thinking_budget']];
        }
        if ($tools !== []) {
            $data['tools'] = $tools;
        }
        if ($schema !== null) {
            $data['output_config'] = ['format'=>['type'=>'json_schema','schema'=>$schema]];
        }
        return $data;
    }

    public function response(array $raw): array
    {
        if (!is_array($raw['content'] ?? null) || !array_is_list($raw['content']) || !is_string($raw['stop_reason'] ?? null)) {
            throw new MarketingAiFailure('invalid_response');
        }
        $text = [];
        $toolCalls = [];
        $thinking = false;
        foreach ($raw['content'] as $block) {
            if (!is_array($block)) {
                throw new MarketingAiFailure('invalid_response');
            }
            if (($block['type'] ?? '') === 'text' && is_string($block['text'] ?? null)) {
                $text[] = $block['text'];
            } elseif (($block['type'] ?? '') === 'tool_use') {
                $toolCalls[] = ['id'=>$block['id'] ?? null,'name'=>$block['name'] ?? null,'arguments'=>$block['input'] ?? null];
            } elseif (in_array($block['type'] ?? null,['thinking','redacted_thinking'],true)) {
                $thinking = true;
            }
        }
        $usage = is_array($raw['usage'] ?? null) ? $raw['usage'] : [];
        $input = self::token($usage['input_tokens'] ?? null);
        if ($input !== null) {
            $input += (self::token($usage['cache_creation_input_tokens'] ?? null) ?? 0) + (self::token($usage['cache_read_input_tokens'] ?? null) ?? 0);
        }
        $stop = match ($raw['stop_reason']) {
            'end_turn','stop_sequence' => 'complete',
            'tool_use' => 'tools',
            'max_tokens','model_context_window_exceeded' => 'context_limit',
            'refusal' => 'refused',
            default => 'incomplete',
        };
        return ['text'=>implode("\n",$text), 'calls'=>self::calls($toolCalls),'stop'=>$stop,
            'input'=>$input,'output'=>self::token($usage['output_tokens'] ?? null),'reasoning_observed'=>$thinking,
            'uses_cache'=>(self::token($usage['cache_creation_input_tokens'] ?? null) ?? 0) > 0 ||
                (self::token($usage['cache_read_input_tokens'] ?? null) ?? 0) > 0,
            'turn'=>['role'=>'assistant','blocks'=>$raw['content']]];
    }
}

final class MarketingAiOpenAi extends MarketingAiProtocol
{
    public function headers(array $provider, string $key): array
    {
        return ['Accept: application/json','Content-Type: application/json','Authorization: Bearer ' . $key];
    }

    public function request(array $model, string $system, array $turns, array $tools, ?array $schema): array
    {
        $options = $model['config'];
        $messages = [['role'=>'system','content'=>$system]];
        foreach ($turns as $turn) {
            if ($turn['role'] === 'tools') {
                foreach ($turn['results'] as $result) {
                    $messages[] = ['role'=>'tool','tool_call_id'=>$result['id'],'content'=>$result['content']];
                }
            } elseif (isset($turn['image'])) {
                $messages[] = ['role'=>'user','content'=>[
                    ['type'=>'text','text'=>$turn['text']],
                    ['type'=>'image_url','image_url'=>['url'=>'data:image/png;base64,' . $turn['image']]],
                ]];
            } else {
                $messages[] = $turn['message'] ?? ['role'=>$turn['role'],'content'=>$turn['text']];
            }
        }
        $data = ['model'=>$model['identifier'],'messages'=>$messages,$options['output_field']=>$options['max_output_tokens']];
        if ($options['temperature'] !== null) {
            $data['temperature'] = $options['temperature'];
        }
        if ($options['reasoning'] !== 'off') {
            $data['reasoning_effort'] = $options['reasoning'];
        }
        if ($tools !== []) {
            $data['tools'] = array_map(static fn (array $tool): array => ['type'=>'function','function'=>[
                'name'=>$tool['name'],'description'=>$tool['description'],'parameters'=>$tool['input_schema'],
            ]],$tools);
        }
        if ($schema !== null) {
            $data['response_format'] = ['type'=>'json_schema','json_schema'=>['name'=>'analysis','strict'=>true,'schema'=>$schema]];
        }
        return $data;
    }

    public function response(array $raw): array
    {
        $choice = $raw['choices'][0] ?? [];
        $message = $choice['message'] ?? null;
        if (!is_array($message) || !is_string($choice['finish_reason'] ?? null)) {
            throw new MarketingAiFailure('invalid_response');
        }
        $toolCalls = [];
        $wireCalls = [];
        foreach (is_array($message['tool_calls'] ?? null) ? $message['tool_calls'] : [] as $call) {
            if (($call['type'] ?? null) !== 'function') {
                throw new MarketingAiFailure('invalid_response');
            }
            $function = $call['function'] ?? [];
            $args = is_string($function['arguments'] ?? null) ? json_decode($function['arguments'],true,20) : null;
            $toolCalls[] = ['id'=>$call['id'] ?? null,'name'=>$function['name'] ?? null,'arguments'=>$args];
            $wireCalls[] = ['id'=>$call['id'] ?? null,'type'=>'function','function'=>$function];
        }
        $usage = is_array($raw['usage'] ?? null) ? $raw['usage'] : [];
        $text = is_string($message['content'] ?? null) ? $message['content'] : '';
        $stop = match ($choice['finish_reason']) {
            'stop' => 'complete',
            'tool_calls' => 'tools',
            'length' => 'context_limit',
            'content_filter' => 'refused',
            default => 'incomplete',
        };
        if (!empty($message['refusal'])) {
            $stop = 'refused';
        }
        $turn = ['role'=>'assistant','content'=>$text];
        if ($wireCalls !== []) {
            $turn['tool_calls'] = $wireCalls;
        }
        return ['text'=>$text,'calls'=>self::calls($toolCalls),'stop'=>$stop,
            'input'=>self::token($usage['prompt_tokens'] ?? null),'output'=>self::token($usage['completion_tokens'] ?? null),
            'reasoning_observed'=>(self::token($usage['completion_tokens_details']['reasoning_tokens'] ?? null) ?? 0) > 0,
            'uses_cache'=>(self::token($usage['prompt_tokens_details']['cached_tokens'] ?? null) ?? 0) > 0,
            'turn'=>['role'=>'assistant','message'=>$turn]];
    }
}
