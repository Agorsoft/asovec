@extends('errors.layout')

@section('code', '419')
@section('title', 'Sesión o página expirada')
@section('icon-background', '#fef3c7')
@section('icon-color', '#b45309')

@section('icon')
    <circle cx="12" cy="12" r="10"/>
    <path d="M12 6v6l4 2"/>
@endsection

@section('message')
    Tu sesión ha caducado o la página ha permanecido
    abierta demasiado tiempo.
@endsection

@section('help')
    Es posible que los cambios que no hayas guardado
    se hayan perdido. Regresa a ASOVEC e inicia sesión
    nuevamente si es necesario.
@endsection

@section('buttons')
    <a href="{{ url('/') }}"
       class="button primary">
        Volver a ASOVEC
    </a>
@endsection
