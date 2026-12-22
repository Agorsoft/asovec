@extends('errors.layout')

@section('code', '500')
@section('title', 'Error interno del servidor')
@section('icon-background', '#fee2e2')
@section('icon-color', '#dc2626')

@section('icon')
    <path d="m21.73 18-8-14a2 2 0 0 0-3.46 0l-8 14A2 2 0 0 0 4 21h16a2 2 0 0 0 1.73-3Z"/>
    <path d="M12 9v4"/>
    <path d="M12 17h.01"/>
@endsection

@section('message')
    Se ha producido un error inesperado al procesar
    tu solicitud.
@endsection

@section('help')
    Antes de repetir una operación, comprueba si los
    cambios se han guardado correctamente.
    Si el problema persiste, contacta con el
    administrador de ASOVEC.
@endsection
