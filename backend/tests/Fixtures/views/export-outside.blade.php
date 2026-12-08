{{-- AccountsExportTest: a print page that asks for files from outside, by a host name and by an IP address; none may load. --}}
@extends('print.layout')

@section('content')
    @foreach (['localhost', '127.0.0.1'] as $host)
        <img src="http://{{ $host }}:{{ $port }}/logo.png" alt="">
        <link rel="stylesheet" href="http://{{ $host }}:{{ $port }}/print.css">
        <iframe src="http://{{ $host }}:{{ $port }}/frame"></iframe>
        <div style="background-image: url('http://{{ $host }}:{{ $port }}/ground.png')">خلفية</div>
        <script src="http://{{ $host }}:{{ $port }}/app.js"></script>
        <script>fetch('http://{{ $host }}:{{ $port }}/fetch'); new Image().src = 'http://{{ $host }}:{{ $port }}/beacon';</script>
    @endforeach
    <style>@import url('http://localhost:{{ $port }}/import.css'); @font-face { font-family: Outside; src: url('http://127.0.0.1:{{ $port }}/font.woff2'); } p { font-family: Outside; }</style>
    <p>صفحة تطلب ملفات من الخارج</p>
@endsection
