<?php
$xml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<x:worksheet xmlns:x="http://schemas.openxmlformats.org/spreadsheetml/2006/main">
  <x:sheetData>
    <x:row r="1"><x:c r="A1"><x:v>1</x:v></x:c></x:row>
  </x:sheetData>
</x:worksheet>';

$sheetXml = $xml;
$sheetXml = preg_replace('/xmlns(:[a-zA-Z0-9_]+)?="[^"]*"/i', '', $sheetXml);
$sheetXml = preg_replace('/(<\/?)[a-zA-Z0-9_]+:/i', '$1', $sheetXml);
echo $sheetXml . "\n";
$sheet = simplexml_load_string($sheetXml, 'SimpleXMLElement', LIBXML_COMPACT | LIBXML_PARSEHUGE);
var_dump($sheet !== false);
var_dump(isset($sheet->sheetData));
var_dump(isset($sheet->sheetData->row));
