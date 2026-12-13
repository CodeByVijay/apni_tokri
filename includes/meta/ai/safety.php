<?php

declare(strict_types=1);

final class MarketingAiSafety
{
    public static function clean(string $text, ?string $key = null): string
    {
        if ($key !== null && $key !== '') {
            $text = str_replace($key,'[redacted]',$text);
        }
        $text = strip_tags($text);
        return trim(preg_replace([
            '/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/', '/\b[A-Z0-9._%+-]+@[A-Z0-9.-]+\.[A-Z]{2,}\b/i',
            '/(?<![A-Za-z0-9])\+?\d(?:[\s().-]*\d){9,}(?![A-Za-z0-9])/',
            '/\b(?:Bearer\s+|(?:api[_ -]?key|token|password)\s*[:=]\s*)[^\s,";]+/i',
            '/\b(?:sk-ant-|sk-proj-|sk-)[a-zA-Z0-9_-]{8,}\b/',
        ],['','[redacted email]','[redacted number]','[redacted credential]','[redacted credential]'],$text) ?? '');
    }

    public static function cleanData(array $data, string $key): array
    {
        foreach ($data as $field => &$value) {
            if (is_array($value)) {
                $value = self::cleanData($value,$key);
            } elseif (is_string($value)) {
                if (in_array($field,['account_id','entity_id','campaign_id','adset_id','ad_id','product_id','variant_id','target_id'],true)
                    && preg_match('/^[1-9][0-9]{0,24}$/D',$value) && !str_contains($value,$key)) {
                    continue;
                }
                $value = self::clean($value,$key);
            }
        }
        unset($value);
        return $data;
    }

    public static function schema(): array
    {
        $string = ['type'=>'string'];
        $strings = ['type'=>'array','items'=>$string];
        $finding = ['type'=>'object','additionalProperties'=>false,'required'=>['statement','basis','evidence_refs'],
            'properties'=>['statement'=>$string,'basis'=>['type'=>'string','enum'=>['confirmed','hypothesis']],'evidence_refs'=>$strings]];
        $recommendation = ['type'=>'object','additionalProperties'=>false,
            'required'=>['action','expected_benefit','risk','success_measure','evidence_refs'],
            'properties'=>['action'=>$string,'expected_benefit'=>$string,'risk'=>$string,'success_measure'=>$string,'evidence_refs'=>$strings]];
        $properties = [
            'executive_summary'=>$string,'key_findings'=>['type'=>'array','items'=>$finding],
            'identified_problems'=>$strings,'possible_causes'=>$strings,'alternative_explanations'=>$strings,
            'recommended_actions'=>['type'=>'array','items'=>$recommendation],
            'confidence_limitations'=>$strings,'missing_information'=>$strings,'follow_up_questions'=>$strings,
        ];
        return ['type'=>'object','properties'=>$properties,'required'=>array_keys($properties),'additionalProperties'=>false];
    }

    public static function result(string $text, array $evidence, string $key, ?array $schema = null): array
    {
        try {
            $parsed = json_decode($text,true,24,JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new MarketingAiFailure('invalid_structured_output');
        }
        self::validate($parsed,$schema ?? self::schema());
        foreach (['key_findings','recommended_actions'] as $field) {
            foreach ($parsed[$field] as $entry) {
                if (($entry['basis'] ?? null) === 'confirmed' && $entry['evidence_refs'] === []) {
                    throw new MarketingAiFailure('invalid_evidence_references');
                }
                foreach ($entry['evidence_refs'] as $ref) {
                    if (!isset($evidence[$ref]) || ($entry['basis'] ?? null) === 'confirmed' && !self::hasFact($evidence[$ref]['data'] ?? [])) {
                        throw new MarketingAiFailure('invalid_evidence_references');
                    }
                }
            }
        }
        return self::cleanData($parsed,$key);
    }

    private static function hasFact(array $result): bool
    {
        if (in_array($result['state'] ?? null,['missing','unavailable','incompatible','incompatible_scope'],true)
            || ($result['source'] ?? null) === 'administrator_assumptions') {
            return false;
        }
        foreach ($result as $name=>$value) {
            if ($name === 'value' && (is_float($value) || is_int($value))) {
                return true;
            }
            if ($name === 'facts' && is_array($value) && $value !== []) {
                return true;
            }
            if (is_array($value) && self::hasFact($value)) {
                return true;
            }
        }
        return false;
    }

    private static function validate($value, array $schema): void
    {
        switch ($schema['type']) {
            case 'string':
                if (!is_string($value) || mb_strlen($value)>3500 || (isset($schema['enum']) && !in_array($value,$schema['enum'],true))) {
                    throw new MarketingAiFailure('invalid_structured_output');
                }
                break;
            case 'array':
                if (!is_array($value) || !array_is_list($value) || count($value)>16) {
                    throw new MarketingAiFailure('invalid_structured_output');
                }
                foreach ($value as $item) {
                    self::validate($item,$schema['items']);
                }
                break;
            case 'object':
                if (!is_array($value) || count($value)!==count($schema['properties'])) {
                    throw new MarketingAiFailure('invalid_structured_output');
                }
                foreach ($schema['properties'] as $field=>$property) {
                    self::validate($value[$field] ?? null,$property);
                }
                break;
        }
    }
}
