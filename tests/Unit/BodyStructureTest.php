<?php

namespace ImapPolyfill\Tests\Unit;

use ImapPolyfill\Message\BodyPart;
use ImapPolyfill\Message\BodyStructure;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

class BodyStructureTest extends TestCase
{
    public function test_builds_a_single_text_part(): void
    {
        $parsed = ['text', 'plain', ['charset', 'us-ascii'], null, null, '7BIT', 10, 1, null, null, null];

        $result = BodyStructure::build(BodyPart::fromBodyStructure($parsed));

        $this->assertSame(0, $result->type); // TYPETEXT
        $this->assertSame(0, $result->encoding); // ENC7BIT
        $this->assertSame(1, $result->ifsubtype);
        $this->assertSame('PLAIN', $result->subtype); // ext-imap uppercases the subtype
        $this->assertSame(0, $result->ifid);
        $this->assertObjectNotHasProperty('id', $result);
        $this->assertSame(0, $result->ifdescription);
        $this->assertSame(10, $result->bytes);
        $this->assertSame(1, $result->lines);
        $this->assertSame(1, $result->ifparameters);
        $this->assertCount(1, $result->parameters);
        $this->assertSame('charset', $result->parameters[0]->attribute);
        $this->assertSame('us-ascii', $result->parameters[0]->value);
        $this->assertSame(0, $result->ifdisposition);
        $this->assertObjectNotHasProperty('parts', $result);
    }

    public function test_builds_a_multipart_with_nested_parts_and_disposition(): void
    {
        $parsed = [
            ['text', 'plain', ['charset', 'us-ascii'], null, null, '7BIT', 10, 1, null, null, null],
            ['APPLICATION', 'OCTET-STREAM', ['name', 'test.bin'], null, null, 'base64', 4, null, ['attachment', ['filename', 'test.bin']], null],
            'mixed',
            ['boundary', 'BOUND1'],
            null,
            null,
        ];

        $result = BodyStructure::build(BodyPart::fromBodyStructure($parsed));

        $this->assertSame(1, $result->type); // TYPEMULTIPART
        $this->assertSame(0, $result->encoding);
        $this->assertSame(0, $result->ifid);
        $this->assertSame(0, $result->ifdescription);
        $this->assertSame('MIXED', $result->subtype);
        $this->assertSame(1, $result->ifparameters);
        $this->assertSame('boundary', $result->parameters[0]->attribute);
        $this->assertCount(2, $result->parts);

        $textPart = $result->parts[0];
        $this->assertSame(0, $textPart->type);
        $this->assertSame('PLAIN', $textPart->subtype);

        $attachmentPart = $result->parts[1];
        $this->assertSame(3, $attachmentPart->type); // TYPEAPPLICATION
        $this->assertSame(3, $attachmentPart->encoding); // ENCBASE64
        $this->assertSame(4, $attachmentPart->bytes);
        $this->assertObjectNotHasProperty('lines', $attachmentPart);
        $this->assertSame(1, $attachmentPart->ifdisposition);
        $this->assertSame('attachment', $attachmentPart->disposition);
        $this->assertSame(1, $attachmentPart->ifdparameters);
        $this->assertSame('filename', $attachmentPart->dparameters[0]->attribute);
        $this->assertSame('test.bin', $attachmentPart->dparameters[0]->value);
    }

    public function test_builds_an_embedded_message_rfc822_with_its_own_nested_parts(): void
    {
        $nestedTextPart = ['text', 'plain', null, null, null, '7BIT', 20, 5, null, null, null];
        $parsed = ['message', 'rfc822', null, null, null, '7BIT', 100, ['fake', 'envelope'], $nestedTextPart, 15, null, null, null];

        $result = BodyStructure::build(BodyPart::fromBodyStructure($parsed));

        $this->assertSame(2, $result->type); // TYPEMESSAGE
        $this->assertSame('RFC822', $result->subtype);
        $this->assertSame(15, $result->lines);
        $this->assertCount(1, $result->parts);
        $this->assertSame(0, $result->parts[0]->type); // TYPETEXT
        $this->assertSame(20, $result->parts[0]->bytes);
    }

    /** @param array<mixed>|null $nestedBody */
    #[TestWith([null])]
    #[TestWith([[]])]
    public function test_an_embedded_message_without_a_body_structure_has_one_default_part(?array $nestedBody): void
    {
        $envelope = array_fill(0, 10, null);
        $parsed = ['message', 'rfc822', null, null, null, '7BIT', 100, $envelope, $nestedBody, 3, null, ['attachment', null], null];

        $result = BodyStructure::build(BodyPart::fromBodyStructure($parsed));

        $this->assertSame(3, $result->lines);
        $this->assertSame('attachment', $result->disposition);
        $this->assertEquals([(object) [
            'type' => 0,
            'encoding' => 0,
            'ifsubtype' => 0,
            'ifdescription' => 0,
            'ifid' => 0,
            'ifdisposition' => 0,
            'ifdparameters' => 0,
            'ifparameters' => 0,
            'parameters' => new \stdClass(),
        ]], $result->parts);
    }

    public function test_id_and_description_are_set_when_present(): void
    {
        $parsed = ['text', 'plain', null, 'part-id-1', 'a description', '7BIT', 10, 1, null, null, null];

        $result = BodyStructure::build(BodyPart::fromBodyStructure($parsed));

        $this->assertSame(1, $result->ifid);
        $this->assertSame('part-id-1', $result->id);
        $this->assertSame(1, $result->ifdescription);
        $this->assertSame('a description', $result->description);
    }

    public function test_disposition_without_parameters(): void
    {
        $parsed = ['text', 'plain', null, null, null, '7BIT', 10, 1, null, ['inline', null], null];

        $result = BodyStructure::build(BodyPart::fromBodyStructure($parsed));

        $this->assertSame(1, $result->ifdisposition);
        $this->assertSame('inline', $result->disposition);
        $this->assertSame(0, $result->ifdparameters);
        $this->assertObjectNotHasProperty('dparameters', $result);
    }

    /**
     * imap_parse_body_structure() fills in what a server left out rather
     * than passing the hole on: a missing subtype is rfc822_default_subtype()
     * of the type, a missing parameter attribute or value is "UNKNOWN".
     */
    public function test_a_subtype_the_server_left_out_is_the_default_one_for_the_type(): void
    {
        $single = BodyStructure::build(BodyPart::fromBodyStructure(['application', null, null, null, null, '7BIT', 4]));
        $this->assertSame(1, $single->ifsubtype);
        $this->assertSame('OCTET-STREAM', $single->subtype);

        $text = BodyStructure::build(BodyPart::fromBodyStructure(['text', null, null, null, null, '7BIT', 10, 1]));
        $this->assertSame('PLAIN', $text->subtype);

        $multi = BodyStructure::build(BodyPart::fromBodyStructure([
            ['text', 'plain', null, null, null, '7BIT', 1, 1],
            null,
        ]));
        $this->assertSame(1, $multi->ifsubtype);
        $this->assertSame('MIXED', $multi->subtype);
    }

    public function test_a_parameter_without_attribute_or_value_reads_as_unknown(): void
    {
        $result = BodyStructure::build(BodyPart::fromBodyStructure(['text', 'plain', ['charset', null, null, 'x'], null, null, '7BIT', 1, 1]));

        $this->assertSame('charset', $result->parameters[0]->attribute);
        $this->assertSame('UNKNOWN', $result->parameters[0]->value);
        $this->assertSame('UNKNOWN', $result->parameters[1]->attribute);
        $this->assertSame('x', $result->parameters[1]->value);
    }
}
