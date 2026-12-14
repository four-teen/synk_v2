<?php
require_once __DIR__.'/assessment_exam_document_lms.php';
require_once __DIR__.'/assessment_tos_bloom_lms.php';

function synk_assessment_tos_item_ranges_lms(array $numbers): string
{
    $ranges = [];
    $start = $end = null;
    foreach ($numbers as $number) {
        if ($end !== null && $number !== $end+1) {
            $ranges[] = $start === $end ? (string)$start : $start.'-'.$end;
            $start = null;
        }
        $start = $start ?? $number;
        $end = $number;
    }
    if ($end !== null) $ranges[] = $start === $end ? (string)$start : $start.'-'.$end;
    return implode(', ',$ranges);
}

function synk_assessment_tos_table_lms(array $itemTopics, array $levels): array
{
    if (!$levels || count($levels) !== count($itemTopics)) {
        throw new RuntimeException('The exam topics and Bloom levels do not match.');
    }
    $levelsInOrder = array_keys(SYNK_TOS_BLOOM_PERCENTAGES_LMS);
    $placements = array_fill_keys($itemTopics,array_fill_keys($levelsInOrder,[]));
    ksort($placements,SORT_NATURAL | SORT_FLAG_CASE);
    foreach ($levels as $index=>$level) {
        $placements[$itemTopics[$index]][$level][] = $index+1;
    }
    $rows = [];
    $totals = array_fill_keys($levelsInOrder,0);
    foreach ($placements as $topic=>$positions) {
        $counts = array_map('count',$positions);
        foreach ($counts as $level=>$count) $totals[$level] += $count;
        $rows[] = array_merge([$topic,''],array_values($counts),[array_sum($counts)],
            array_values(array_map('synk_assessment_tos_item_ranges_lms',$positions)));
    }
    $size = count($levels);
    $percentages = array_map(static function (int $percentage): string {
        return $percentage.'%';
    },array_values(SYNK_TOS_BLOOM_PERCENTAGES_LMS));
    return ['rows'=>$rows,'percentages'=>$percentages,
        'note'=>'Bloom levels are estimated. Percentages are targets, and counts reflect the questions selected.',
        'total'=>array_merge(['TOTAL',''],array_values($totals),[$size],array_fill(0,count($totals),''))];
}

function synk_assessment_tos_text_lms(DOMElement $node, string $text): void
{
    $lines = explode("\n",synk_exam_word_text_lms($text));
    $node->textContent = array_shift($lines);
    $doc = $node->ownerDocument;
    $run = $node->parentNode;
    foreach ($lines as $line) {
        $run->appendChild(synk_exam_word_element_lms($doc,'br'));
        $run->appendChild(synk_exam_word_element_lms($doc,'t'))->textContent = $line;
    }
}

function synk_assessment_tos_row_lms(DOMXPath $xpath, DOMElement $row, array $values): void
{
    foreach ($values as $index=>$value) {
        $slot = $xpath->query('.//w:t[text()="{{TOS_CELL_'.$index.'}}"]',$row)->item(0);
        if (!$slot) throw new RuntimeException('The TOS template is missing a table cell.');
        synk_assessment_tos_text_lms($slot,(string)$value);
    }
}

function synk_assessment_tos_docx_lms(array $labels, array $table, string $professorName): string
{
    return synk_assessment_word_docx_lms(__DIR__.'/templates/assessment-tos_lms.docx',
        static function (DOMDocument $doc, DOMXPath $xpath) use ($labels,$table,$professorName): void {
            $date = new DateTimeImmutable('now',new DateTimeZone('Asia/Manila'));
            $slots = ['EXAM'=>$labels['exam'],'COURSE'=>$labels['course'],'TERM'=>$labels['term'],'NOTES'=>$table['note'],
                'PREPARED'=>$professorName ?: '________________________','DATE'=>$date->format('F j, Y')];
            foreach ($slots as $name=>$value) {
                $slot = $xpath->query('//w:t[text()="{{TOS_'.$name.'}}"]')->item(0);
                if (!$slot) throw new RuntimeException('The TOS template is missing a content slot.');
                synk_assessment_tos_text_lms($slot,$value);
            }
            $rows = $xpath->query('/w:document/w:body/w:tbl[1]/w:tr');
            if ($rows->length !== 7) throw new RuntimeException('The TOS template has an invalid table.');
            $header = $rows->item(4);
            foreach ($table['percentages'] as $index=>$percentage) {
                $slot = $xpath->query('w:tc['.($index+3).']//w:t',$header)->item(0);
                if (!$slot) throw new RuntimeException('The TOS template is missing a percentage cell.');
                synk_assessment_tos_text_lms($slot,$percentage);
            }
            $prototype = $rows->item(5);
            foreach ($table['rows'] as $values) {
                $row = $prototype->parentNode->insertBefore($prototype->cloneNode(true),$prototype);
                synk_assessment_tos_row_lms($xpath,$row,$values);
            }
            $prototype->parentNode->removeChild($prototype);
            synk_assessment_tos_row_lms($xpath,$rows->item(6),array_slice($table['total'],1,null,true));
        });
}
