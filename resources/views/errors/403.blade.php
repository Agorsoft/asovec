@extends('errors.layout')

@section('code', '403')
@section('title', 'Acceso no autorizado')
@section('icon-background', '#fef3c7')
@section('icon-color', '#b45309')

@section('icon')
    <path d="M12 22s8-4 8-11V5l-8-3-8 3v6c0 7 8 11 8 11"/>
    <path d="M12 8v4"/>
    <path d="M12 16h.01"/>
@endsection

@section('message')
    No dispones de los permisos necesarios para acceder
    a esta página o realizar esta operación.
@endsection

@section('help')
    Si necesitas acceder a esta funcionalidad,
    contacta con el administrador de ASOVEC.
@endsection
