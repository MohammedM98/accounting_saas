{{-- ExportTest: a print page with scripts, inline, as an attribute and as a URL; none may run while Chromium prints it. --}}
@extends('print.layout')

@section('content')
    <p id="inline">INLINE DID NOT RUN</p>
    <p id="handler">HANDLER DID NOT RUN</p>
    <p id="frame">FRAME DID NOT RUN</p>
    <script>document.getElementById('inline').textContent = 'INLINE RAN';</script>
    <img src="data:image/png;base64,AAAA" alt="" onerror="document.getElementById('handler').textContent = 'HANDLER RAN'">
    <iframe src="javascript:parent.document.getElementById('frame').textContent = 'FRAME RAN'"></iframe>
@endsection
