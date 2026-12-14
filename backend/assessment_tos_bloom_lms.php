<?php

const SYNK_TOS_BLOOM_PERCENTAGES_LMS = ['R'=>15,'U'=>20,'A'=>20,'An'=>25,'E'=>10,'C'=>10];

// Infer the task asked of the student. Generic lead-ins such as "identify"
// and "which is best" are shared across levels and need context.
function synk_assessment_bloom_level_lms(array $question): string
{
    $prompt = str_replace(["\r\n","\r"],"\n",$question['prompt']);
    $prose = preg_replace('/^[ \t]*(\x60{3,})[^\n]*\n.*?(?:^[ \t]*\1\x60*[ \t]*(?:\n|$)|\z)/ms',' ',$prompt);
    $hasCodeBlock = $prose !== $prompt;
    $stem = preg_replace('/[ \t\n]+/',' ',preg_replace('/\x60+[^\x60\n]+\x60+/',' [code] ',$prose));
    $stem = trim(preg_replace('/^\s*\d+[.)]\s+|\*+/','',$stem));

    // Evaluating an expression means applying a procedure to compute its value.
    if (preg_match('/^evaluate (?:the |this |each )?(?:expression|equation|formula|integral|\[code\])/i',$stem)) return 'A';

    // Read specific task cues before generic wording such as
    // "explain" in "explain which part causes the error."
    $tasks = [
        'C'=>[
            '/(?:^|\bhow (?:would|could|can) you )\b(?:design|redesign|devise|invent|compose|formulate|propose)\s+(?:an?|your own)\b/i',
            '/(?:^|\bhow (?:would|could|can) you )\b(?:create|develop|generate|construct|write)\s+(?:an? )?(?:original|new|novel|your own)\b/i',
            '/\b(?:combine|integrate|synthesize) (?:\S+\s+){1,15}(?:into|to produce) an? (?:new|novel|original)\b/i',
        ],
        'E'=>[
            '/^(?:evaluate|appraise|critique|judge|justify|defend|recommend|rank)\b/i',
            '/\b(?:best (?:justifies|supports|satisfies|meets|balances|addresses)|most (?:appropriate|effective|efficient|reliable|suitable|defensible|credible|cost-effective|secure))\b/i',
            '/\b(?:strongest|weakest|most convincing) (?:evidence|argument|justification|reason|conclusion)\b/i',
            '/\b(?:which|what)\b.{0,140}\b(?:should (?:you|they|we|the \w+) (?:recommend|prioritize|adopt)|would you (?:recommend|choose))\b/i',
        ],
        'An'=>[
            '/^(?:analy[sz]e|decompose|differentiate|distinguish|diagnose|debug|troubleshoot|break down)\b/i',
            '/\b(?:root cause|underlying cause|relationship between|contributed to|accounts for the difference|interacts? with)\b/i',
            '/\bwhich (?:line|part|condition|component)\b.{0,100}\b(?:should be changed|needs? to be changed|caus(?:es|ed)|is responsible)\b/i',
            '/\bwhich\b.{0,100}\bbest explains\b.{0,60}\b(?:error|failure|difference|unexpected|incorrect)\b/i',
            '/\b(?:which|what)\b.{0,140}\b(?:caus(?:e[ds]?|ing)|leads? to|responsible for)\b.{0,60}\b(?:error|bug|failure|crash|incorrect|unexpected|discrepancy|conflict|infinite loop)\b/i',
            '/\b(?:why (?:does|did)\b.{0,120}\b(?:fail|crash|return (?:the wrong|an incorrect)|produce different)|where (?:is|does)\b.{0,90}\b(?:bug|fault|error))\b/i',
        ],
        'A'=>[
            '/^(?:apply|calculate|compute|solve|execute|simulate|trace|implement|convert|demonstrate)\b/i',
            '/\bhow (?:many|much) .{0,130}\b(?:after|remain|result|iterations?|times)\b/i',
            '/\bwhat (?:will|would|does) (?:the |this |that )?(?:following |given )?(?:code\b|program\b|script\b|loop\b|\[code\]).{0,60}\b(?:output|print|display|return|evaluate to)\b/i',
            '/\bwhat (?:is|will be|would be) (?:the )?(?:output|result|return value|printed|displayed|returned)\b/i',
            '/\b(?:what|which) (?:word |label |message |number |value )?(?:is|will be|would be) (?:printed|displayed|returned)\b/i',
            '/\b(?:use|using|apply|applying)\b.{0,90}\b(?:formula|rule|procedure|algorithm|equation)\b.{0,90}\b(?:find|determine|calculat\w*|comput\w*|solve|result)\b/i',
            '/\bwhich (?:code|expression|command|formula|statement|query|snippet)\b.{0,120}\b(?:returns?|prints?|calculates?|computes?|would (?:display|produce|return|print)|correctly (?:displays?|counts?|adds?|sorts?|filters?))\b/i',
        ],
        'U'=>[
            '/^(?:explain|interpret|paraphrase|summari[sz]e|classify|describe|illustrate)\b/i',
            '/\b(?:why (?:is|are|do|does|did|would)|what (?:does|do)\b.{0,95}\b(?:mean|represent|indicate)|(?:purpose|main idea|meaning) of)\b/i',
            '/\b(?:which|what)\b.{0,120}\b(?:example of|best (?:explains|illustrates|summari[sz]es|describes)|shows how|happens when)\b/i',
        ],
    ];
    foreach ($tasks as $level=>$patterns) {
        foreach ($patterns as $pattern) {
            if (preg_match($pattern,$stem)) return $level;
        }
    }
    // Short calculation and code-tracing prompts sometimes omit an action verb.
    if ($hasCodeBlock && preg_match('/\b(?:value|result|how many|after|next)\b/i',$stem)) return 'A';
    if (preg_match('/\b(?:what is|find|value of)\b/i',$stem)
        && preg_match('/\d\s*(?:[+*\/×÷]|\s-\s)\s*-?\d/u',$prose)) return 'A';

    $numericChoices = count(array_filter($question['options'],static function (string $choice): bool {
        return is_numeric(trim($choice));
    }));
    if ($numericChoices >= 2 && preg_match('/\b(?:given|after|per second|per hour)\b/i',$stem)
        && preg_match('/\b(?:how (?:many|much)|what (?:is|will|would) (?:the|its))\b/i',$stem)) return 'A';

    // Direct recognition and prompts with no stronger task evidence are Remembering.
    return 'R';
}
