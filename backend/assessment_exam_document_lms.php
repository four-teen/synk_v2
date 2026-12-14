<?php

const SYNK_EXAM_WORD_NS_LMS = 'http://schemas.openxmlformats.org/wordprocessingml/2006/main';

function synk_exam_word_element_lms(DOMDocument $doc, string $name, array $attributes = []): DOMElement
{
    $element = $doc->createElementNS(SYNK_EXAM_WORD_NS_LMS,'w:'.$name);
    foreach ($attributes as $key => $value) $element->setAttributeNS(SYNK_EXAM_WORD_NS_LMS,'w:'.$key,(string)$value);
    return $element;
}

function synk_exam_word_text_lms(string $text): string
{
    $text = str_replace(["\r\n","\r"],"\n",$text);
    return preg_replace('/[^\x{9}\x{A}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]/u','',$text) ?? '';
}

function synk_exam_word_run_lms(DOMElement $paragraph, string $text, bool $code = false): void
{
    $doc = $paragraph->ownerDocument;
    $run = synk_exam_word_element_lms($doc,'r');
    $props = $run->appendChild(synk_exam_word_element_lms($doc,'rPr'));
    $font = $code ? 'Courier New' : 'Arial';
    $props->appendChild(synk_exam_word_element_lms($doc,'rFonts',['ascii'=>$font,'hAnsi'=>$font,'cs'=>$font]));
    $text = synk_exam_word_text_lms($text);
    if ($code) $text = str_replace("\t",'    ',$text);
    foreach (preg_split('/([\n\t])/',$text,-1,PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY) as $part) {
        if ($part === "\n" || $part === "\t") {
            $run->appendChild(synk_exam_word_element_lms($doc,$part === "\n" ? 'br' : 'tab'));
        } else {
            $node = $run->appendChild(synk_exam_word_element_lms($doc,'t'));
            $node->setAttributeNS('http://www.w3.org/XML/1998/namespace','xml:space','preserve');
            $node->appendChild($doc->createTextNode($part));
        }
    }
    $paragraph->appendChild($run);
}

function synk_exam_word_inline_lms(DOMElement $paragraph, string $text): void
{
    $parts = preg_split('/(`[^`\n]+`)/',$text,-1,PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY);
    foreach ($parts as $part) {
        $isCode = $part[0] === '`' && substr($part,-1) === '`' && strlen($part) > 2 && strpos(substr($part,1,-1),'`') === false;
        synk_exam_word_run_lms($paragraph,$isCode ? substr($part,1,-1) : $part,$isCode);
    }
}

function synk_exam_word_paragraph_lms(DOMDocument $doc, int $left, int $hanging, int $before, int $after, bool $keepNext): DOMElement
{
    $paragraph = synk_exam_word_element_lms($doc,'p');
    $props = $paragraph->appendChild(synk_exam_word_element_lms($doc,'pPr'));
    if ($keepNext) $props->appendChild(synk_exam_word_element_lms($doc,'keepNext'));
    if ($hanging) {
        $tabs = $props->appendChild(synk_exam_word_element_lms($doc,'tabs'));
        $tabs->appendChild(synk_exam_word_element_lms($doc,'tab',['val'=>'left','pos'=>$left]));
    }
    $props->appendChild(synk_exam_word_element_lms($doc,'spacing',['before'=>$before,'after'=>$after,'line'=>240,'lineRule'=>'auto']));
    if ($left) $props->appendChild(synk_exam_word_element_lms($doc,'ind',['left'=>$left,'hanging'=>$hanging]));
    return $paragraph;
}

function synk_exam_word_question_lms(DOMDocument $doc, int $number, string $prompt, int $numberIndent): DOMElement
{
    $paragraph = synk_exam_word_paragraph_lms($doc,$numberIndent,$numberIndent,0,60,true);
    synk_exam_word_run_lms($paragraph,$number.".\t");
    $fence = 0;
    $first = true;
    $blankLines = 0;
    $afterFence = false;
    foreach (explode("\n",$prompt) as $line) {
        if (!$fence && preg_match('/^[ \t]*(`{3,})[ \t]*(?:[a-zA-Z0-9_.+-]+)?[ \t]*$/D',$line,$matches)) {
            $fence = strlen($matches[1]);
            $blankLines = 0;
            continue;
        }
        if ($fence && preg_match('/^[ \t]*(`{3,})[ \t]*$/D',$line,$matches) && strlen($matches[1]) >= $fence) {
            $fence = 0;
            $afterFence = true;
            continue;
        }
        if (preg_match('/^[\s\p{Z}]*$/uD',$line)) {
            // Keep intentional paragraph breaks in prose, except beside a code block.
            if (!$fence && !$afterFence) $blankLines++;
            continue;
        }
        if (!$first) synk_exam_word_run_lms($paragraph,str_repeat("\n",$blankLines+1));
        if ($fence) synk_exam_word_run_lms($paragraph,$line,true);
        else synk_exam_word_inline_lms($paragraph,$line);
        $first = false;
        $blankLines = 0;
        $afterFence = false;
    }
    return $paragraph;
}

function synk_exam_word_pair_choices_lms(array $choices): bool
{
    foreach ($choices as $choice) {
        if (preg_match('/[\r\n\t]/',$choice)) return false;
        // Approximate the printed width in points, including wide characters and the choice label.
        $width = preg_match_all('/./us',$choice) * 6.7
            + preg_match_all('/[MWmw@%&]|[^\x00-\x7F]/u',$choice) * 5
            - preg_match_all('/[ ilI!.,:\x27]/',$choice) * 3;
        if ($width > 194) return false;
    }
    return true;
}

function synk_exam_word_choice_lms(DOMDocument $doc, array $choices, int $index, bool $inTable, bool $keepNext): DOMElement
{
    $paragraph = synk_exam_word_paragraph_lms($doc,$inTable ? 300 : 825,300,0,$keepNext ? 35 : 0,$keepNext);
    if (isset($choices[$index])) {
        synk_exam_word_run_lms($paragraph,chr(65+$index).".\t");
        synk_exam_word_inline_lms($paragraph,$choices[$index]);
    }
    return $paragraph;
}

function synk_exam_word_choice_table_lms(DOMDocument $doc, array $choices): DOMElement
{
    // Page width minus the template margins and choice indent, split evenly in twips.
    $columnWidth = 4664;
    $table = synk_exam_word_element_lms($doc,'tbl');
    $props = $table->appendChild(synk_exam_word_element_lms($doc,'tblPr'));
    $props->appendChild(synk_exam_word_element_lms($doc,'tblW',['w'=>$columnWidth*2,'type'=>'dxa']));
    $props->appendChild(synk_exam_word_element_lms($doc,'tblInd',['w'=>420,'type'=>'dxa']));
    $borders = $props->appendChild(synk_exam_word_element_lms($doc,'tblBorders'));
    foreach (['top','left','bottom','right','insideH','insideV'] as $edge) {
        $borders->appendChild(synk_exam_word_element_lms($doc,$edge,['val'=>'nil']));
    }
    $props->appendChild(synk_exam_word_element_lms($doc,'tblLayout',['type'=>'fixed']));
    $grid = $table->appendChild(synk_exam_word_element_lms($doc,'tblGrid'));
    for ($col = 0; $col < 2; $col++) $grid->appendChild(synk_exam_word_element_lms($doc,'gridCol',['w'=>$columnWidth]));
    $count = count($choices);
    for ($offset = 0; $offset < $count; $offset += 2) {
        $row = $table->appendChild(synk_exam_word_element_lms($doc,'tr'));
        $row->appendChild(synk_exam_word_element_lms($doc,'trPr'))->appendChild(synk_exam_word_element_lms($doc,'cantSplit'));
        for ($col = 0; $col < 2; $col++) {
            $cell = $row->appendChild(synk_exam_word_element_lms($doc,'tc'));
            $cell->appendChild(synk_exam_word_element_lms($doc,'tcPr'))
                ->appendChild(synk_exam_word_element_lms($doc,'tcW',['w'=>$columnWidth,'type'=>'dxa']));
            $cell->appendChild(synk_exam_word_choice_lms($doc,$choices,$offset+$col,true,$offset+2 < $count));
        }
    }
    return $table;
}

function synk_exam_word_size_body_lms(DOMXPath $xpath, DOMElement $nameLine): void
{
    $doc = $nameLine->ownerDocument;
    $paragraphs = $xpath->query('self::w:p | following-sibling::w:p | following-sibling::w:tbl//w:p',$nameLine);
    foreach ($paragraphs as $paragraph) {
        if (!$xpath->query('w:pPr',$paragraph)->length) {
            $paragraph->insertBefore(synk_exam_word_element_lms($doc,'pPr'),$paragraph->firstChild);
        }
        // Size both the text runs and the paragraph marks so line heights follow the text.
        foreach ($xpath->query('w:pPr | .//w:r',$paragraph) as $container) {
            $properties = $xpath->query('w:rPr',$container)->item(0);
            if (!$properties) {
                $properties = $container->insertBefore(synk_exam_word_element_lms($doc,'rPr'),
                    $container->localName === 'r' ? $container->firstChild : null);
            }
            foreach (['sz','szCs'] as $tag) {
                $size = $xpath->query('w:'.$tag,$properties)->item(0);
                if (!$size) $size = $properties->appendChild(synk_exam_word_element_lms($doc,$tag));
                $size->setAttributeNS(SYNK_EXAM_WORD_NS_LMS,'w:val','20');
            }
        }
    }
}

function synk_assessment_word_docx_lms(string $template, callable $fill): string
{
    if (!class_exists('ZipArchive') || !class_exists('DOMDocument') || !is_file($template)) {
        throw new DomainException('The Word template is unavailable. Contact your administrator.',503);
    }
    $path = tempnam(sys_get_temp_dir(),'synk-exam-');
    if ($path === false) throw new RuntimeException('Unable to prepare the Word document.');
    $archive = new ZipArchive();
    $opened = false;
    try {
        if (!copy($template,$path) || $archive->open($path) !== true) throw new RuntimeException('Unable to open the Word template.');
        $opened = true;
        $doc = new DOMDocument();
        $xml = $archive->getFromName('word/document.xml');
        if ($xml === false || !$doc->loadXML($xml,LIBXML_NONET)) throw new RuntimeException('The Word template is invalid.');
        $xpath = new DOMXPath($doc);
        $xpath->registerNamespace('w',SYNK_EXAM_WORD_NS_LMS);
        $fill($doc,$xpath);
        if (!$archive->addFromString('word/document.xml',$doc->saveXML())) throw new RuntimeException('Unable to write the Word document.');
        $closed = $archive->close();
        $opened = false;
        if (!$closed) throw new RuntimeException('Unable to finish the Word document.');
        $document = file_get_contents($path);
        if ($document === false) throw new RuntimeException('Unable to download the Word document.');
        return $document;
    } finally {
        if ($opened) $archive->close();
        unlink($path);
    }
}

function synk_assessment_exam_docx_lms(string $course, string $term, array $items): string
{
    return synk_assessment_word_docx_lms(__DIR__.'/templates/assessment-exam_lms.docx',
        static function (DOMDocument $doc, DOMXPath $xpath) use ($course,$term,$items): void {
            $slots = [];
            foreach (['COURSE','TERM','ITEMS'] as $name) {
                $slots[$name] = $xpath->query('/w:document/w:body/w:p/w:r/w:t[text()="{{EXAM_'.$name.'}}"]')->item(0);
                if (!$slots[$name]) throw new RuntimeException('The exam template is missing a content slot.');
            }
            $nameLine = $xpath->query('/w:document/w:body/w:p[starts-with(normalize-space(.),"Name:")]')->item(0);
            if (!$nameLine) throw new RuntimeException('The exam template is missing the student information line.');
            $slots['COURSE']->textContent = synk_exam_word_text_lms($course);
            $slots['TERM']->textContent = synk_exam_word_text_lms($term);
            $marker = $slots['ITEMS']->parentNode->parentNode;
            $body = $marker->parentNode;
            $directions = synk_exam_word_paragraph_lms($doc,0,0,80,80,true);
            synk_exam_word_run_lms($directions,'Read each question carefully. Circle the letter of the best answer.');
            $body->insertBefore($directions,$marker);
            $numberIndent = max(420,135 * strlen((string)count($items)) + 95);
            foreach ($items as $index => $item) {
                $body->insertBefore(synk_exam_word_question_lms($doc,$index+1,$item['prompt'],$numberIndent),$marker);
                $choices = $item['choices'];
                if (synk_exam_word_pair_choices_lms($choices)) {
                    $body->insertBefore(synk_exam_word_choice_table_lms($doc,$choices),$marker);
                } else {
                    foreach (array_keys($choices) as $option) {
                        $body->insertBefore(synk_exam_word_choice_lms($doc,$choices,$option,false,$option+1 < count($choices)),$marker);
                    }
                }
            }
            $body->removeChild($marker);
            synk_exam_word_size_body_lms($xpath,$nameLine);
        });
}
