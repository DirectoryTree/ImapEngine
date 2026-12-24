<?php

use DirectoryTree\ImapEngine\BodyStructure;
use DirectoryTree\ImapEngine\BodyStructurePart;

test('a single part is the root of the body structure', function (): void {
    $data = parseBodyStructureResponse(
        '* 1 FETCH (BODYSTRUCTURE ("text" "plain" ("charset" "utf-8") NIL NIL "7bit" 100 5) UID 1)'
    );

    $structure = BodyStructure::fromListData($data);

    expect($structure->contentType())->toBe('text/plain');
    expect($structure->subtype())->toBe('plain');
    expect($structure->parameters())->toBe(['charset' => 'utf-8']);
    expect($structure->isMultipart())->toBeFalse();
    expect($structure->root())->toBe($structure->text());
    expect($structure->find('1'))->toBe($structure->root());
    expect($structure->root()->parts())->toBe([]);
    expect($structure->parts())->toBe([$structure->root()]);
    expect($structure->flatten())->toBe([$structure->root()]);
    expect($structure->toArray())->toBe($structure->root()->toArray());
    expect($structure)->toHaveCount(1);
});

test('a multipart message with one child retains its own content type and boundary', function (): void {
    $data = parseBodyStructureResponse(
        '* 1 FETCH (BODYSTRUCTURE (("text" "plain" NIL NIL NIL "7bit" 11 1) "mixed" ("boundary" "solo")) UID 1)'
    );

    $structure = BodyStructure::fromListData($data);

    expect($structure)->toHaveCount(1);
    expect($structure->isMultipart())->toBeTrue();
    expect($structure->contentType())->toBe('multipart/mixed');
    expect($structure->boundary())->toBe('solo');
    expect($structure->root()->partNumber())->toBeNull();
    expect($structure->find('1'))->toBe($structure->text());
    expect($structure->text()->contentType())->toBe('text/plain');
});

test('it finds numbered multipart parents as well as their children', function (): void {
    $data = parseBodyStructureResponse(
        '* 1 FETCH (BODYSTRUCTURE ((("text" "plain" NIL NIL NIL "7bit" 11 1) ("text" "html" NIL NIL NIL "7bit" 18 1) "alternative" ("boundary" "inner")) ("application" "pdf" NIL NIL NIL "base64" 42 NIL ("attachment" ("filename" "invoice.pdf"))) "mixed" ("boundary" "outer")) UID 1)'
    );

    $structure = BodyStructure::fromListData($data);
    $alternative = $structure->find('1');
    $attachment = $structure->find('2');

    expect($alternative)->toBeInstanceOf(BodyStructurePart::class);
    expect($alternative->contentType())->toBe('multipart/alternative');
    expect($alternative->boundary())->toBe('inner');
    expect($alternative->parts())->toBe([$structure->text(), $structure->html()]);
    expect($structure->boundary())->toBe('outer');
    expect($structure->parts())->toBe([$alternative, $attachment]);
    expect($structure->find('1.1'))->toBe($structure->text());
    expect($structure->find('1.2'))->toBe($structure->html());
    expect($structure->find('1.3'))->toBeNull();
    expect($structure->flatten())->toBe([$structure->text(), $structure->html(), $attachment]);
    expect($structure->attachments())->toBe([$attachment]);
    expect($attachment->filename())->toBe('invoice.pdf');

    $array = json_decode(json_encode($structure), true);

    expect($array['parts'][0]['part_number'])->toBe('1');
    expect($array['parts'][0]['parts'][1]['part_number'])->toBe('1.2');
});

test('multipart disposition and language fields are kept separate from parameters', function (): void {
    $data = parseBodyStructureResponse(
        '* 1 FETCH (BODYSTRUCTURE (("text" "plain" NIL NIL NIL "7bit" 11 1) "mixed" NIL ("inline" NIL) ("en" "fr")) UID 1)'
    );

    $structure = BodyStructure::fromListData($data);

    expect($structure->parameters())->toBe([]);
    expect($structure->root()->isInline())->toBeTrue();
});

test('it parses a simple text/plain message as BodyStructurePart', function (): void {
    $listData = parseBodyStructureResponse(
        '* 1 FETCH (BODYSTRUCTURE ("text" "plain" ("charset" "utf-8") NIL NIL "7bit" 100 5 NIL NIL NIL) UID 1)'
    );

    $part = BodyStructurePart::fromListData($listData);

    expect($part)->toBeInstanceOf(BodyStructurePart::class);
    expect($part->contentType())->toBe('text/plain');
    expect($part->charset())->toBe('utf-8');
    expect($part->encoding())->toBe('7bit');
    expect($part->size())->toBe(100);
    expect($part->lines())->toBe(5);
    expect($part->partNumber())->toBe('1');
    expect($part->description())->toBeNull();
});

test('it preserves plain content descriptions', function (): void {
    $listData = parseBodyStructureResponse(
        '* 1 FETCH (BODYSTRUCTURE ("application" "pdf" NIL NIL "A PDF invoice" "base64" 5000 NIL NIL NIL NIL) UID 1)'
    );

    $part = BodyStructurePart::fromListData($listData);

    expect($part->description())->toBe('A PDF invoice');
    expect($part->toArray()['description'])->toBe('A PDF invoice');
});

test('it decodes MIME encoded content descriptions', function (): void {
    $listData = parseBodyStructureResponse(
        '* 1 FETCH (BODYSTRUCTURE ("application" "pdf" NIL NIL "=?iso-8859-1?Q?123456_-_von_Beispiel_GmbH_vom_01.01.2025_Pauschale?= =?iso-8859-1?Q?_f=FCr_Zustellungen=5F.pdf?=" "base64" 5000 NIL NIL NIL NIL) UID 1)'
    );

    $part = BodyStructurePart::fromListData($listData);

    expect($part->description())->toBe('123456 - von Beispiel GmbH vom 01.01.2025 Pauschale für Zustellungen_.pdf');
    expect($part->toArray()['description'])->toBe('123456 - von Beispiel GmbH vom 01.01.2025 Pauschale für Zustellungen_.pdf');
});

test('it parses a multipart/alternative message as BodyStructure', function (): void {
    $listData = parseBodyStructureResponse(
        '* 1 FETCH (BODYSTRUCTURE (("text" "plain" ("charset" "utf-8") NIL NIL "quoted-printable" 11 1 NIL NIL NIL) ("text" "html" ("charset" "utf-8") NIL NIL "quoted-printable" 18 1 NIL NIL NIL) "alternative" ("boundary" "Aq14h3UL") NIL NIL) UID 1)'
    );

    $structure = BodyStructure::fromListData($listData);

    expect($structure)->toBeInstanceOf(BodyStructure::class);
    expect($structure->contentType())->toBe('multipart/alternative');
    expect($structure->parts())->toHaveCount(2);

    $textPart = $structure->text();
    expect($textPart)->not->toBeNull();
    expect($textPart->contentType())->toBe('text/plain');
    expect($textPart->partNumber())->toBe('1');

    $htmlPart = $structure->html();
    expect($htmlPart)->not->toBeNull();
    expect($htmlPart->contentType())->toBe('text/html');
    expect($htmlPart->partNumber())->toBe('2');
});

test('it flattens the body structure', function (): void {
    $listData = parseBodyStructureResponse(
        '* 1 FETCH (BODYSTRUCTURE (("text" "plain" ("charset" "utf-8") NIL NIL "7bit" 100 5 NIL NIL NIL) ("text" "html" ("charset" "utf-8") NIL NIL "7bit" 200 10 NIL NIL NIL) "alternative" ("boundary" "abc") NIL NIL) UID 1)'
    );

    $structure = BodyStructure::fromListData($listData);
    $parts = $structure->flatten();

    expect($parts)->toHaveCount(2);
    expect($parts[0]->isText())->toBeTrue();
    expect($parts[1]->isHtml())->toBeTrue();
});

test('it finds a part by its number', function (): void {
    $listData = parseBodyStructureResponse(
        '* 1 FETCH (BODYSTRUCTURE (("text" "plain" ("charset" "utf-8") NIL NIL "7bit" 100 5 NIL NIL NIL) ("text" "html" ("charset" "utf-8") NIL NIL "7bit" 200 10 NIL NIL NIL) "alternative" ("boundary" "abc") NIL NIL) UID 1)'
    );

    $structure = BodyStructure::fromListData($listData);

    $part = $structure->find('2');
    expect($part)->not->toBeNull();
    expect($part->isHtml())->toBeTrue();

    $notFound = $structure->find('99');
    expect($notFound)->toBeNull();
});

test('it detects attachments in the body structure', function (): void {
    $listData = parseBodyStructureResponse(
        '* 1 FETCH (BODYSTRUCTURE (("text" "plain" ("charset" "utf-8") NIL NIL "7bit" 100 5 NIL NIL NIL) ("application" "pdf" ("name" "document.pdf") NIL NIL "base64" 5000 NIL ("attachment" ("filename" "document.pdf")) NIL NIL) "mixed" ("boundary" "abc") NIL NIL) UID 1)'
    );

    $structure = BodyStructure::fromListData($listData);

    expect($structure->hasAttachments())->toBeTrue();
    expect($structure->attachmentCount())->toBe(1);

    $attachments = $structure->attachments();
    expect($attachments[0]->filename())->toBe('document.pdf');
    expect($attachments[0]->contentType())->toBe('application/pdf');
});

test('it decodes continued attachment filenames', function (): void {
    $listData = parseBodyStructureResponse(
        '* 1 FETCH (BODYSTRUCTURE (("text" "plain" ("charset" "utf-8") NIL NIL "7bit" 100 5 NIL NIL NIL) ("application" "pdf" ("name*1" "attachment_name_part_1.pdf" "name*0" "attachment_name_part_0") NIL NIL "base64" 5000 NIL ("attachment" ("filename*1" "attachment_name_part_1.pdf" "filename*0" "attachment_name_part_0")) NIL NIL) "mixed" ("boundary" "abc") NIL NIL) UID 1)'
    );

    $structure = BodyStructure::fromListData($listData);
    $attachment = $structure->attachments()[0];

    expect($attachment->filename())->toBe('attachment_name_part_0attachment_name_part_1.pdf');
    expect($attachment->parameters())->toBe([
        'name' => 'attachment_name_part_0attachment_name_part_1.pdf',
    ]);
    expect($attachment->disposition()?->parameters())->toBe([
        'filename' => 'attachment_name_part_0attachment_name_part_1.pdf',
    ]);
});

test('it decodes extended content type names when no disposition is present', function (): void {
    $listData = parseBodyStructureResponse(
        '* 1 FETCH (BODYSTRUCTURE (("text" "plain" ("charset" "utf-8") NIL NIL "7bit" 100 5 NIL NIL NIL) ("application" "pdf" ("name*1" "2026.pdf" "name*0*" "utf-8\'\'invoice%20") NIL NIL "base64" 5000 NIL NIL NIL NIL) "mixed" ("boundary" "abc") NIL NIL) UID 1)'
    );

    $structure = BodyStructure::fromListData($listData);
    $attachment = $structure->attachments()[0];

    expect($attachment->filename())->toBe('invoice 2026.pdf');
    expect($attachment->parameters())->toBe([
        'name' => 'invoice 2026.pdf',
    ]);
});

test('it converts BodyStructurePart to array', function (): void {
    $listData = parseBodyStructureResponse(
        '* 1 FETCH (BODYSTRUCTURE ("text" "plain" ("charset" "utf-8") NIL NIL "7bit" 100 5 NIL NIL NIL) UID 1)'
    );

    $part = BodyStructurePart::fromListData($listData);

    $array = $part->toArray();

    expect($array)->toBeArray();
    expect($array['type'])->toBe('text');
    expect($array['subtype'])->toBe('plain');
    expect($array['content_type'])->toBe('text/plain');
});

test('it converts BodyStructure to array', function (): void {
    $listData = parseBodyStructureResponse(
        '* 1 FETCH (BODYSTRUCTURE (("text" "plain" ("charset" "utf-8") NIL NIL "7bit" 100 5 NIL NIL NIL) ("text" "html" ("charset" "utf-8") NIL NIL "7bit" 200 10 NIL NIL NIL) "alternative" ("boundary" "abc") NIL NIL) UID 1)'
    );

    $structure = BodyStructure::fromListData($listData);
    $array = $structure->toArray();

    expect($array)->toBeArray();
    expect($array['content_type'])->toBe('multipart/alternative');
    expect($array['subtype'])->toBe('alternative');
    expect($array['parts'])->toHaveCount(2);
});

test('it identifies inline disposition in body structure part', function (): void {
    $listData = parseBodyStructureResponse(
        '* 1 FETCH (BODYSTRUCTURE (("text" "html" ("charset" "utf-8") NIL NIL "7bit" 100 5 NIL NIL NIL) ("image" "png" ("name" "logo.png") "<cid123>" NIL "base64" 1000 NIL ("inline" ("filename" "logo.png")) NIL NIL) "related" ("boundary" "abc") NIL NIL) UID 1)'
    );

    $structure = BodyStructure::fromListData($listData);
    $parts = $structure->flatten();

    $imagePart = $parts[1];
    expect($imagePart->isInline())->toBeTrue();
    expect($imagePart->isAttachment())->toBeFalse();
    expect($imagePart->id())->toBe('<cid123>');
});

test('it does not emit warnings when non-scalar tokens appear in message/rfc822 structure fields', function (): void {
    $listData = parseBodyStructureResponse(
        '* 1 FETCH (BODYSTRUCTURE ("MESSAGE" "RFC822" NIL NIL NIL "7BIT" 3456 (NIL NIL NIL NIL NIL NIL NIL NIL NIL NIL) ("TEXT" "PLAIN" ("charset" "utf-8") NIL NIL "7BIT" 100 10 NIL NIL NIL) 42) UID 1)'
    );

    set_error_handler(static function (int $severity, string $message, string $file, int $line): never {
        throw new ErrorException($message, 0, $severity, $file, $line);
    });

    try {
        $part = BodyStructurePart::fromListData($listData);
    } finally {
        restore_error_handler();
    }

    expect($part->contentType())->toBe('message/rfc822');
    expect($part->size())->toBe(3456);
    expect($part->lines())->toBeNull();
});

test('it makes BodyStructure countable', function (): void {
    $listData = parseBodyStructureResponse(
        '* 1 FETCH (BODYSTRUCTURE (("text" "plain" ("charset" "utf-8") NIL NIL "7bit" 100 5 NIL NIL NIL) ("text" "html" ("charset" "utf-8") NIL NIL "7bit" 200 10 NIL NIL NIL) "alternative" ("boundary" "abc") NIL NIL) UID 1)'
    );

    $structure = BodyStructure::fromListData($listData);

    expect(count($structure))->toBe(2);
});

test('it makes BodyStructure iterable', function (): void {
    $listData = parseBodyStructureResponse(
        '* 1 FETCH (BODYSTRUCTURE (("text" "plain" ("charset" "utf-8") NIL NIL "7bit" 100 5 NIL NIL NIL) ("text" "html" ("charset" "utf-8") NIL NIL "7bit" 200 10 NIL NIL NIL) "alternative" ("boundary" "abc") NIL NIL) UID 1)'
    );

    $structure = BodyStructure::fromListData($listData);
    $parts = [];

    foreach ($structure as $part) {
        $parts[] = $part;
    }

    expect($parts)->toHaveCount(2);
    expect($parts[0])->toBeInstanceOf(BodyStructurePart::class);
    expect($parts[1])->toBeInstanceOf(BodyStructurePart::class);
});
