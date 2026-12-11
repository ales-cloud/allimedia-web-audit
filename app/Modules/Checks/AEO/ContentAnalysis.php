<?php

declare(strict_types=1);

namespace App\Modules\Checks\AEO;

use DOMElement;
use DOMXPath;

final class ContentAnalysis
{
    /** @return array<string, int|bool> */
    public function extract(DOMXPath $xpath): array
    {
        $facts = array_fill_keys(['main', 'intro', 'questions', 'answers', 'definitions', 'lists', 'tables', 'faq_questions', 'faq_duplicates', 'faq_empty', 'contact', 'about', 'operator', 'author_profiles', 'sources', 'references', 'dates'], 0);
        $facts['heuristic'] = true;
        $roots = $xpath->query('//main|//article|//*[@role="main"]');
        $root = $roots->item(0);
        $facts['main'] = $roots->length;
        $facts['intro'] = $root === null ? 0 : (int) ($xpath->query('.//p[normalize-space(.)!=""]', $root)->length > 0);
        $questions = [];
        foreach ($xpath->query('//h1|//h2|//h3|//h4|//dt|//summary') as $i => $heading) {
            if ($i >= 200) {
                break;
            }
            $text = mb_strtolower(trim($heading->textContent));
            $question = str_ends_with($text, '?') || (bool) preg_match('/^(?:jak|co|proč|kdy|kde|kolik|kdo|what|how|why|when|where|who)\b/u', $text);
            $facts['definitions'] += $heading->nodeName === 'dt' ? 1 : 0;
            if (!$question) {
                continue;
            }
            $facts['questions']++;
            $answer = $heading->nextSibling;
            while ($answer !== null && (!$answer instanceof DOMElement || trim($answer->textContent) === '')) {
                $answer = $answer->nextSibling;
            }
            $hasAnswer = $answer instanceof DOMElement && in_array($answer->tagName, ['p', 'div', 'dd', 'ul', 'ol', 'table'], true) && trim($answer->textContent) !== '';
            if (!$hasAnswer && $heading instanceof DOMElement) {
                $controls = $heading->getAttribute('aria-controls');
                if ($controls === '') {
                    $control = $xpath->query('.//*[@aria-controls]', $heading)->item(0);
                    $controls = $control instanceof DOMElement ? $control->getAttribute('aria-controls') : '';
                }
                if (preg_match('/^[A-Za-z][A-Za-z0-9_-]{0,100}$/D', $controls)) {
                    $target = $xpath->query('//*[@id="'.$controls.'"]')->item(0);
                    $hasAnswer = $target !== null && trim($target->textContent) !== '';
                }
            }
            $facts['answers'] += $hasAnswer ? 1 : 0;
            $facts['faq_questions']++;
            $hash = hash('sha256', preg_replace('/\s+/u', ' ', $text));
            $facts['faq_duplicates'] += isset($questions[$hash]) ? 1 : 0;
            $questions[$hash] = true;
            $facts['faq_empty'] += !$hasAnswer ? 1 : 0;
        }
        $facts['lists'] = $xpath->query('//main//ul|//main//ol|//article//ul|//article//ol')->length;
        $facts['tables'] = $xpath->query('//main//table|//article//table')->length;
        $facts['dates'] = $xpath->query('//time[@datetime]|//meta[@property="article:published_time" or @property="article:modified_time"]')->length;
        foreach ($xpath->query('//a[@href]') as $i => $link) {
            if ($i >= 200) {
                break;
            }
            assert($link instanceof DOMElement);
            $text = mb_strtolower(mb_substr($link->textContent.' '.$link->getAttribute('href'), 0, 2048));
            foreach (['contact' => '/kontakt|contact|mailto:|tel:/u', 'about' => '~o[- /](?:nás|nas|mně|mne)|about[- /]?(?:us|me)?~u',
                'operator' => '/provozovatel|impressum|legal[- ]notice|company[- ]details/u', 'author_profiles' => '/autor|author|redaktor/u',
                'sources' => '/zdroj|source|bibliograf|citation/u', 'references' => '/reference|case[- ]stud|případov|pripadov|testimonial/u'] as $metric => $pattern) {
                $facts[$metric] += preg_match($pattern, $text) ? 1 : 0;
            }
        }
        return $facts;
    }
}
