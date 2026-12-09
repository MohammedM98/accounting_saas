{{-- ExportTest: a print page with scripts, inline, as an attribute and as a URL; none may run while Chromium prints it. --}}
@extends('print.layout')

@section('content')
    <p id="left">SCRIPT DID NOT RUN</p>
    <script>document.getElementById('left').textContent = 'SCRIPT RAN INLINE';</script>
    <img src="data:image/gif;base64,R0lGODlhAQABAAAAACw=" alt="" onerror="document.body.append('SCRIPT RAN ONERROR')">
    <iframe src="javascript:parent.document.body.append('SCRIPT RAN URL')"></iframe>
@endsection
