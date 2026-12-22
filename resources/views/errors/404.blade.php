@extends('errors.layout')

@section('code', '404')
@section('title', 'Página no encontrada')
@section('icon-background', '#dbeafe')
@section('icon-color', '#2563eb')

@section('icon')
    <path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2v-8"/>
    <path d="M14 2v6h6"/>
    <circle cx="14" cy="14" r="3"/>
    <path d="m16.1 16.1 3.4 3.4"/>
@endsection

@section('message')
    La página o el recurso que estás buscando
    no existe o ya no está disponible.
@endsection

@section('help')
    Comprueba la dirección introducida o regresa
    al inicio para continuar utilizando ASOVEC.
@endsection
