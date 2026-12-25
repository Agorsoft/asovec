<x-filament-panels::page>
    <x-filament::section>
        <x-slot name="heading">1. Seleccionar destinatarios</x-slot>
        <p>Selecciona personas que hayan autorizado WhatsApp. Solo podrás preparar conversaciones individuales. Los mensajes se revisan y se envían manualmente desde la cuenta de WhatsApp de la asociación.</p>

        <form wire:submit="applyFilters" style="margin-top:1rem">
            <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,13rem),1fr));gap:1rem">
                <label>
                    <span>Buscar por nombre, apellidos o número de socio</span>
                    <x-filament::input.wrapper>
                        <x-filament::input type="search" wire:model="filters.search" maxlength="100" />
                    </x-filament::input.wrapper>
                </label>
                <label>
                    <span>Tipo</span>
                    <x-filament::input.wrapper>
                        <x-filament::input.select wire:model="filters.type">
                            <option value="">Todos</option>
                            @foreach (\App\Enums\MemberType::cases() as $type)
                                <option value="{{ $type->value }}">{{ $type->getLabel() }}</option>
                            @endforeach
                        </x-filament::input.select>
                    </x-filament::input.wrapper>
                </label>
                <label>
                    <span>Estado</span>
                    <x-filament::input.wrapper>
                        <x-filament::input.select wire:model="filters.status">
                            <option value="">Todos</option>
                            @foreach (\App\Enums\MemberStatus::cases() as $status)
                                <option value="{{ $status->value }}">{{ $status->label() }}</option>
                            @endforeach
                        </x-filament::input.select>
                    </x-filament::input.wrapper>
                </label>
                @if ($canFilterQuotas)
                    <label>
                        <span>Cuotas</span>
                        <x-filament::input.wrapper>
                            <x-filament::input.select wire:model="filters.quotas">
                                <option value="">Sin filtro de cuotas</option>
                                <option value="pending">Con cuotas pendientes o vencidas</option>
                            </x-filament::input.select>
                        </x-filament::input.wrapper>
                    </label>
                @endif
                @if ($canFilterEvents)
                    <label>
                        <span>Evento</span>
                        <x-filament::input.wrapper>
                            <x-filament::input.select wire:model="filters.event">
                                <option value="">Sin filtro de evento</option>
                                @foreach ($events as $id => $name)
                                    <option value="{{ $id }}">{{ $name }}</option>
                                @endforeach
                            </x-filament::input.select>
                        </x-filament::input.wrapper>
                    </label>
                    <label>
                        <span>Estado de inscripción (requiere evento)</span>
                        <x-filament::input.wrapper>
                            <x-filament::input.select wire:model="filters.registration">
                                <option value="">Pendientes y confirmadas</option>
                                <option value="Pendiente">Pendientes</option>
                                <option value="Confirmada">Confirmadas</option>
                            </x-filament::input.select>
                        </x-filament::input.wrapper>
                    </label>
                @endif
            </div>
            <div style="margin-top:1rem;display:flex;align-items:center;gap:.75rem;flex-wrap:wrap">
                <x-filament::button type="submit" color="gray" wire:loading.attr="disabled">Aplicar filtros</x-filament::button>
                <span>Aplicar filtros reinicia la selección actual.</span>
            </div>
            @error('filters')
                <p role="alert" style="margin-top:.5rem;color:#dc2626">{{ $message }}</p>
            @enderror
        </form>

        <div style="margin-top:1.25rem;display:flex;justify-content:space-between;align-items:center;gap:.75rem;flex-wrap:wrap">
            <span>{{ $total }} coincidencias con autorización y teléfono informado</span>
            <x-filament::button size="sm" color="gray" wire:click="selectPage" wire:loading.attr="disabled" :disabled="$candidates->isEmpty()">Seleccionar página</x-filament::button>
        </div>

        <div style="overflow-x:auto;margin-top:.75rem">
            <table style="width:100%;text-align:left;border-collapse:collapse">
                <thead>
                    <tr style="border-bottom:1px solid rgba(128,128,128,.3)">
                        <th scope="col" style="padding:.5rem">Persona</th>
                        <th scope="col" style="padding:.5rem">Tipo / estado</th>
                        <th scope="col" style="padding:.5rem">Teléfono</th>
                        <th scope="col" style="padding:.5rem">Selección</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($candidates as $member)
                        @php($phone = \App\Services\WhatsAppCommunication::recipientPhone($member))
                        <tr wire:key="candidate-{{ $member->id }}" style="border-bottom:1px solid rgba(128,128,128,.2)">
                            <td style="padding:.5rem">{{ $member->full_name }} @if ($member->member_number) ({{ $member->member_number }}) @endif</td>
                            <td style="padding:.5rem">{{ $member->member_type->getLabel() }} / {{ $member->status->label() }}</td>
                            <td style="padding:.5rem;white-space:nowrap">{{ $phone ? '+'.$phone : 'Formato inválido' }}</td>
                            <td style="padding:.5rem">
                                @if (isset($selected[$member->id]))
                                    <x-filament::button size="sm" color="gray" wire:click="removeRecipient({{ $member->id }})" wire:loading.attr="disabled">Quitar</x-filament::button>
                                @elseif ($phone)
                                    <x-filament::button size="sm" color="gray" wire:click="selectRecipient({{ $member->id }})" wire:loading.attr="disabled">Seleccionar</x-filament::button>
                                @else
                                    <x-filament::badge color="warning">No disponible</x-filament::badge>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="4" style="padding:1rem">No hay destinatarios con estos filtros.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        @php($visiblePage = min($resultPage, $pages))
        <div style="margin-top:.75rem;display:flex;align-items:center;justify-content:space-between;gap:.75rem;flex-wrap:wrap">
            <x-filament::button size="sm" color="gray" wire:click="changePage({{ $visiblePage - 1 }})" :disabled="$visiblePage <= 1" wire:loading.attr="disabled">Anterior</x-filament::button>
            <span>Página {{ $visiblePage }} de {{ $pages }}</span>
            <x-filament::button size="sm" color="gray" wire:click="changePage({{ $visiblePage + 1 }})" :disabled="$visiblePage >= $pages" wire:loading.attr="disabled">Siguiente</x-filament::button>
        </div>
    </x-filament::section>

    <x-filament::section>
        <x-slot name="heading">2. Preparar el mensaje común</x-slot>
        <div style="display:flex;gap:.75rem;align-items:flex-end;flex-wrap:wrap">
            <label style="flex:1;min-width:12rem">
                <span>Plantilla de ejemplo</span>
                <x-filament::input.wrapper>
                    <x-filament::input.select wire:model="template">
                        @foreach (\App\Services\WhatsAppCenter::templates() as $key => $item)
                            <option value="{{ $key }}">{{ $item['label'] }}</option>
                        @endforeach
                    </x-filament::input.select>
                </x-filament::input.wrapper>
            </label>
            <x-filament::button color="gray" wire:click="loadTemplate" wire:loading.attr="disabled">Cargar plantilla</x-filament::button>
        </div>
        <label style="display:block;margin-top:1rem">
            <span>Mensaje común</span>
            <x-filament::input.wrapper>
                <textarea class="fi-input" wire:model="draft" rows="6" maxlength="1000" style="width:100%;padding:.75rem;background:transparent"></textarea>
            </x-filament::input.wrapper>
        </label>
        <p style="margin-top:.5rem">Variables disponibles: <code>{nombre}</code>, <code>{nombre_completo}</code> y <code>{asociacion}</code>. Se sustituyen al revisar cada destinatario. No incluyas datos sensibles ni enlaces privados.</p>
        @error('draft')
            <p role="alert" style="margin-top:.5rem;color:#dc2626">{{ $message }}</p>
        @enderror
    </x-filament::section>

    <x-filament::section>
        <x-slot name="heading">3. Revisar y abrir conversaciones</x-slot>
        <div style="display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:.75rem">
            <strong>{{ count($selected) }} / {{ \App\Services\WhatsAppCenter::MAX_RECIPIENTS }} seleccionados · {{ count($prepared) }} preparados</strong>
            <x-filament::button color="gray" size="sm" wire:click="clearSelection" :disabled="$selected === []" wire:loading.attr="disabled">Vaciar selección</x-filament::button>
        </div>
        <p style="margin-top:.5rem">Preparado no significa enviado. La selección y el borrador son temporales y se pierden al salir de esta página.</p>
        @error('selection')
            <p role="alert" style="margin-top:.5rem;color:#dc2626">{{ $message }}</p>
        @enderror
        @if ($reviewId !== null)
            <div style="margin-top:1rem;padding:1rem;border:1px solid rgba(128,128,128,.35);border-radius:.5rem" wire:key="review-{{ $reviewId }}">
                <strong>Revisar: {{ $reviewName }} · +{{ $selected[$reviewId] }}</strong>
                <form wire:submit="prepareMessage">
                    <label style="display:block;margin-top:.75rem">
                        <span>Mensaje para esta persona</span>
                        <x-filament::input.wrapper>
                            <textarea class="fi-input" wire:model="message" rows="6" maxlength="1000" style="width:100%;padding:.75rem;background:transparent"></textarea>
                        </x-filament::input.wrapper>
                    </label>
                    @error('message')
                        <p role="alert" style="margin-top:.5rem;color:#dc2626">{{ $message }}</p>
                    @enderror
                    <div style="margin-top:.75rem;display:flex;gap:.75rem;flex-wrap:wrap">
                        <x-filament::button type="submit" color="success" wire:loading.attr="disabled">Preparar mensaje</x-filament::button>
                        <x-filament::button type="button" color="gray" wire:click="closeReview" wire:loading.attr="disabled">Cancelar</x-filament::button>
                    </div>
                </form>
            </div>
        @endif
        <div style="margin-top:.75rem">
            @forelse ($selected as $id => $phone)
                @php($member = $queue->get($id))
                <div wire:key="queue-{{ $id }}" style="display:flex;align-items:center;justify-content:space-between;gap:.75rem;flex-wrap:wrap;padding:.65rem 0;border-bottom:1px solid rgba(128,128,128,.2)">
                    <div>
                        <strong>{{ $member?->full_name ?? 'Destinatario no disponible' }}</strong>
                        · +{{ $phone }}
                        @if (\App\Services\WhatsAppCommunication::recipientPhone($member) !== $phone)
                            <x-filament::badge color="warning">Revisar datos</x-filament::badge>
                        @elseif (isset($prepared[$id]))
                            <x-filament::badge color="success">Preparado</x-filament::badge>
                        @else
                            <x-filament::badge color="gray">Pendiente</x-filament::badge>
                        @endif
                    </div>
                    <div style="display:flex;gap:.5rem;flex-wrap:wrap">
                        <x-filament::button color="gray" size="sm" wire:click="reviewRecipient({{ $id }})" wire:loading.attr="disabled" :disabled="\App\Services\WhatsAppCommunication::recipientPhone($member) !== $phone">Revisar mensaje</x-filament::button>
                        <x-filament::button color="gray" size="sm" wire:click="removeRecipient({{ $id }})" wire:loading.attr="disabled">Quitar</x-filament::button>
                    </div>
                </div>
            @empty
                <p>No hay destinatarios seleccionados.</p>
            @endforelse
        </div>
    </x-filament::section>
</x-filament-panels::page>
