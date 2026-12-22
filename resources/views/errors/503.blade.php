@extends('errors.layout')

@section('code', '503')
@section('title', 'Servicio temporalmente no disponible')
@section('icon-background', '#f3e8ff')
@section('icon-color', '#9333ea')

@section('icon')
    <path d="M14.7 6.3a1 1 0 0 0 0 1.4l1.6 1.6a1 1 0 0 0 1.4 0l3.77-3.77a6 6 0 0 1-7.94 7.94l-6.91 6.91a2.12 2.12 0 0 1-3-3l6.91-6.91a6 6 0 0 1 7.94-7.94Z"/>
@endsection

@section('message')
    ASOVEC está realizando tareas de mantenimiento
    o no está disponible temporalmente.
@endsection

@section('help')
    Disculpa las molestias.
    Inténtalo de nuevo más tarde.
@endsection

@section('buttons')
    <a href="{{ url('/') }}"
       class="button primary">
        Volver a ASOVEC
    </a>
@endsection
