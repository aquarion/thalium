<?php

namespace Tests\Unit;

use App\Service\PDFBoxService;
use Mockery;
use Tests\TestCase;

/**
 * Each <div> in PDFBox's HTML export is one PDF page; blank pages must keep their slot so later page numbers are right.
 */
class PDFBoxParsePagesTest extends TestCase
{
    /**
     * @param  list<string>  $lines  the HTML output of the PDFBox CLI, one element per line
     */
    private function parse(array $lines): array
    {
        $parser = Mockery::mock(PDFBoxService::class)->makePartial();
        $parser->shouldReceive('run_pdfbox')->once()->andReturn(implode("\r\n", $lines));

        $result = $parser->parsePages();

        return [$result, $parser->getPages()];
    }// end parse()

    public function test_a_blank_middle_page_keeps_its_slot(): void
    {
        [$result, $pages] = $this->parse([
            '<div style="page-break-before:always; page-break-after:always">',
            '<p>First text</p>',
            '<div style="page-break-before:always; page-break-after:always">',
            '<p></p>',
            '<div style="page-break-before:always; page-break-after:always">',
            '<p>Third text</p>',
        ]);

        $this->assertTrue($result);
        $this->assertCount(3, $pages);
        $this->assertSame('First text', $pages[0]);
        $this->assertSame('', $pages[1]);
        $this->assertSame('Third text', $pages[2]);
    }// end test_a_blank_middle_page_keeps_its_slot()

    public function test_a_blank_first_page_is_kept(): void
    {
        [$result, $pages] = $this->parse(['<div>', '<div>', 'Second page text']);

        $this->assertTrue($result);
        $this->assertSame(['', 'Second page text'], $pages);
    }// end test_a_blank_first_page_is_kept()

    public function test_the_last_page_is_flushed_without_a_trailing_div(): void
    {
        [, $pages] = $this->parse(['<div>', 'One', '<div>', 'Two', 'more of two']);

        $this->assertSame(['One', 'Two more of two'], $pages);
    }// end test_the_last_page_is_flushed_without_a_trailing_div()

    public function test_an_all_blank_document_has_pages_but_no_searchable_content(): void
    {
        [$result, $pages] = $this->parse(['<div>', '<div>', '<div>']);

        $this->assertFalse($result);
        $this->assertSame(['', '', ''], $pages);
    }// end test_an_all_blank_document_has_pages_but_no_searchable_content()

    public function test_output_with_no_div_has_no_pages(): void
    {
        [$result, $pages] = $this->parse(['<html><body>', 'stray text', '</body></html>']);

        $this->assertFalse($result);
        $this->assertSame([], $pages);
    }// end test_output_with_no_div_has_no_pages()

    public function test_the_html_preamble_before_the_first_div_is_not_page_one(): void
    {
        [$result, $pages] = $this->parse([
            '<html><head><title>x</title></head><body>',
            'preamble text',
            '<div>',
            'Real first page',
        ]);

        $this->assertTrue($result);
        $this->assertSame(['Real first page'], $pages);
    }// end test_the_html_preamble_before_the_first_div_is_not_page_one()
}
