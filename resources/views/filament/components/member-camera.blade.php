
<div
    x-data="{
        opened: false,
        ready: false,
        captured: false,
        busy: false,
        stream: null,
        photo: null,
        preview: '',
        error: '',
        generation: 0,

        async startCamera() {
            this.stopCamera();
            this.error = '';
            this.opened = false;

            const form = this.$el.closest('form');
            const upload = form?.querySelector('[data-member-photo-upload]');
            const root = upload?.querySelector('.filepond--root');

            const pond = root && window.FilePond
                ? window.FilePond.find(root)
                : null;

            if (!pond || pond.disabled) {
                this.error = 'El campo de fotografía no está disponible.';
                return;
            }

            if (pond.getFiles().length > 0) {
                this.error = 'Para capturar una nueva fotografía, retire primero la existente pulsando sobre la X.';
                return;
            }

            this.opened = true;
            this.busy = true;

            const generation = this.generation;

            if (!navigator.mediaDevices?.getUserMedia) {
                this.error = 'La cámara requiere HTTPS o un entorno local compatible.';
                this.busy = false;
                return;
            }

            try {
                const stream = await navigator.mediaDevices.getUserMedia({
                    video: {
                        facingMode: { ideal: 'user' },
                        width: { ideal: 1280 },
                        height: { ideal: 960 }
                    },
                    audio: false
                });

                if (generation !== this.generation) {
                    stream.getTracks().forEach(track => track.stop());
                    return;
                }

                this.stream = stream;

                await this.$nextTick();

                this.$refs.video.srcObject = stream;
                await this.$refs.video.play();

                this.ready = true;
            } catch (error) {
                if (generation !== this.generation) return;

                this.stopCamera();

                this.error = error.name === 'NotAllowedError'
                    ? 'No se ha autorizado el acceso a la cámara.'
                    : 'No se ha podido acceder a la cámara.';
            } finally {
                if (generation === this.generation) {
                    this.busy = false;
                }
            }
        },

        async capturePhoto() {
            const video = this.$refs.video;

            if (!video.videoWidth || !video.videoHeight) return;

            this.busy = true;
            const generation = this.generation;

            try {
                const canvas = document.createElement('canvas');
                const scale = Math.min(1, 1280 / Math.max(
                    video.videoWidth,
                    video.videoHeight
                ));

                canvas.width = Math.round(video.videoWidth * scale);
                canvas.height = Math.round(video.videoHeight * scale);

                canvas.getContext('2d').drawImage(
                    video, 0, 0, canvas.width, canvas.height
                );

                const blob = await new Promise(resolve =>
                    canvas.toBlob(resolve, 'image/jpeg', 0.9)
                );

                if (generation !== this.generation) return;

                if (!blob || blob.size > 4096 * 1024) {
                    throw new Error('Imagen no válida');
                }

                this.photo = new File([blob], 'captura.jpg', {
                    type: 'image/jpeg'
                });

                this.preview = URL.createObjectURL(blob);
                this.captured = true;
                this.releaseStream();
            } catch (error) {
                this.error = 'No se ha podido capturar la fotografía.';
            } finally {
                if (generation === this.generation) {
                    this.busy = false;
                }
            }
        },

        async acceptPhoto() {
            if (!this.photo || this.busy) return;

            this.error = '';

            const form = this.$el.closest('form');
            const upload = form?.querySelector('[data-member-photo-upload]');
            const root = upload?.querySelector('.filepond--root');

            const pond = root && window.FilePond
                ? window.FilePond.find(root)
                : null;

            if (!pond || pond.disabled) {
                this.error = 'El campo de fotografía no está disponible.';
                return;
            }

            if (pond.getFiles().length > 0) {
                this.error = 'Retire primero la fotografía existente pulsando sobre la X.';
                return;
            }

            this.busy = true;

            const generation = this.generation;

            try {
                await pond.addFile(this.photo);

                if (generation !== this.generation) return;

                this.closeCamera();

            } catch (error) {
                if (generation !== this.generation) return;

                console.error('Error al incorporar la fotografía:', error);

                this.error = 'No se ha podido incorporar la fotografía.';

            } finally {
                if (generation === this.generation) {
                    this.busy = false;
                }
            }
        },
        releaseStream() {
            if (this.stream) {
                this.stream.getTracks().forEach(track => track.stop());
                this.stream = null;
            }

            if (this.$refs.video) {
                this.$refs.video.srcObject = null;
            }

            this.ready = false;
        },

        stopCamera() {
            this.generation++;
            this.releaseStream();

            if (this.preview) {
                URL.revokeObjectURL(this.preview);
            }

            this.preview = '';
            this.photo = null;
            this.captured = false;
            this.busy = false;
        },

        closeCamera() {
            this.stopCamera();
            this.opened = false;
            this.error = '';
        },

        destroy() {
            this.stopCamera();
        }
    }"
    x-on:keydown.escape.window="closeCamera()"
    x-on:livewire:navigating.document="closeCamera()"
    x-on:pagehide.window="closeCamera()"
>
    <x-filament::button
        type="button"
        color="gray"
        icon="heroicon-o-camera"
        x-on:click="startCamera()"
        x-bind:disabled="opened"
    >
        Capturar foto
    </x-filament::button>
    <p
        x-show="error && !opened"
        x-text="error"
        x-cloak
        role="alert"
        class="mt-2 text-sm text-gray-500 dark:text-gray-400"
    ></p>
    <div x-show="opened" x-cloak class="mt-4 space-y-3">

        <video
            x-ref="video"
            x-show="!captured"
            autoplay
            muted
            playsinline
            class="w-full rounded-lg bg-black"
        ></video>

        <img
            x-show="captured"
            x-bind:src="preview || null"
            alt="Fotografía capturada"
            class="w-full rounded-lg"
        />

        <p
            x-show="busy"
            class="text-sm text-gray-500"
        >
            Procesando...
        </p>

        <p
            x-show="error"
            x-text="error"
            role="alert"
            class="text-sm text-danger-600"
        ></p>

        <div class="flex flex-wrap gap-2">

            <x-filament::button
                type="button"
                icon="heroicon-o-camera"
                x-show="ready && !captured"
                x-bind:disabled="busy"
                x-on:click="capturePhoto()"
            >
                Capturar
            </x-filament::button>

            <x-filament::button
                type="button"
                color="success"
                icon="heroicon-o-check"
                x-show="captured"
                x-bind:disabled="busy"
                x-on:click="acceptPhoto()"
            >
                Aceptar
            </x-filament::button>

            <x-filament::button
                type="button"
                color="gray"
                icon="heroicon-o-arrow-path"
                x-show="captured || error"
                x-bind:disabled="busy"
                x-on:click="startCamera()"
            >
                Repetir
            </x-filament::button>

            <x-filament::button
                type="button"
                color="gray"
                x-on:click="closeCamera()"
            >
                Cancelar
            </x-filament::button>

        </div>
    </div>
</div>
