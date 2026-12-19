<template>
  <main class="main">

    <div class="loading-overlay" v-if="isLoading">
      <div class="loading-container">
        <div class="spinner"></div>
        <div class="loading-text">CARGANDO...</div>
      </div>
    </div>

    <Toast :breakpoints="{ '920px': { width: '100%', right: '0', left: '0' } }" style="padding-top: 10px;"
      appendTo="body" :baseZIndex="99999"></Toast>

    <Panel>

      <template #header>
        <div class="panel-header-actions">

          <div class="panel-header-left">
            <i class="pi pi-book panel-icon"></i>

            <h4 class="panel-title">
              DATOS DE EMPRESA
            </h4>
          </div>

          <Button v-if="estadoInputs && empresaSeleccionada" :disabled="isLoading" icon="pi pi-pencil" :label="mostrarLabel ? 'Editar' : ''"
            class="btn-accion-principal btn-sm" @click="estadoCampos" />

        </div>
      </template>

      <div class="info-panel">
        <div class="info-header" @click="mostrarInfo = !mostrarInfo">
          <div class="info-title">
            <i class="pi pi-info-circle"></i>
            <span>Información</span>
          </div>

          <i class="toggle-icon" :class="[
            mostrarInfo ? 'pi pi-chevron-down open' : 'pi pi-chevron-right'
          ]"></i>
        </div>

        <div class="info-content" :class="{ open: mostrarInfo }">
          Seleccione la empresa que desea editar. Su logo se guarda de forma independiente.
          El fondo del login sigue siendo general para todo el sistema.
        </div>
      </div>

      <!-- Sección de Información General -->
      <div class="empresa-container">

        <!-- SECCION EMPRESA -->
        <div class="info-section">
          <h5 class="section-title">
            <i class="pi pi-building"></i>
            Selección de Empresa
          </h5>

          <div class="p-fluid formgrid grid">
            <div class="field col-12 md:col-6">
              <label class="formulario-field-label">
                <i class="pi pi-building"></i>
                Seleccione la Empresa
                <span class="campo-required">*</span>
              </label>

              <Dropdown v-model="empresa_id" :options="arrayEmpresas" optionLabel="nombre" optionValue="id"
                placeholder="Seleccione una empresa" :disabled="!estadoInputs || isLoading" @change="buscarEmpresaPorId" class="dropdown-full" />
            </div>
          </div>
        </div>

        <!-- INFORMACION GENERAL -->
        <div class="info-section">
          <h5 class="section-title">
            <i class="pi pi-info-circle"></i>
            Información General
          </h5>

          <div class="p-fluid formgrid grid">

            <div class="field col-12 md:col-6">
              <label class="formulario-field-label">
                <i class="pi pi-building"></i>
                Nombre de Empresa
                <span class="campo-required">*</span>
              </label>
              <InputText id="nombre" v-model="nombre" placeholder="Ingrese el nombre de la empresa"
                :disabled="estadoInputs" class="input-full" autocomplete="off"/>
            </div>

            <div class="field col-12 md:col-6">
              <label class="formulario-field-label">
                <i class="pi pi-id-card"></i>
                NIT de Empresa
                <span class="campo-required">*</span>
              </label> 
              <InputText id="nit" v-model="nit" placeholder="Ingrese el NIT" :disabled="estadoInputs" class="input-full" autocomplete="off" />
            </div>

            <div class="field col-12 md:col-6">
              <label class="formulario-field-label">
                <i class="pi pi-map-marker"></i>
                Dirección de Empresa
                <span class="campo-required">*</span>
              </label> 
              <InputText id="direccion" v-model="direccion" placeholder="Ingrese la dirección"
                :disabled="estadoInputs" class="input-full" autocomplete="off"/>
            </div>

            <div class="field col-12 md:col-6">
              <label class="formulario-field-label">
                <i class="pi pi-phone"></i>
                Teléfono de Empresa
                <span class="campo-required">*</span>
              </label>
              <InputText id="telefono" v-model="telefono" placeholder="Ingrese el teléfono" :disabled="estadoInputs" class="input-full" autocomplete="off" />
            </div>

            <template v-if="esControlSistema">

            <div class="field col-12 md:col-6">
              <label for="razonSocial" class="required-field">
                <span class="required-icon">*</span>
                Razón Social Factura
              </label>

              <InputText
                id="razonSocial"
                v-model="razonSocial"
                placeholder="Ingrese la razón social"
                :disabled="estadoInputs"
                class="input-full"
                autocomplete="off"
              />
            </div>

            <div class="field col-12 md:col-6">
              <label for="token" class="required-field">
                <span class="required-icon">*</span>
                Token Facturación
              </label>

              <InputText
                id="token"
                v-model="token_siat"
                placeholder="Ingrese el token"
                :disabled="estadoInputs"
                class="input-full"
                autocomplete="off"
              />
            </div>

          </template>
          </div>
        </div>

      </div>

      <!-- Sección de Imágenes -->
      <div class="images-section">
        <h5 class="section-title">
          <i class="pi pi-image"></i> Imágenes del Sistema
        </h5>

        <div class="images-grid">
          <!-- Sección Logo Principal -->
          <div class="image-card">
            <div class="image-header">
              <h6>Logo de la empresa</h6>
              <span v-if="empresaSeleccionada" class="image-info">{{ empresaSeleccionada.nombre }} — NIT {{ empresaSeleccionada.nit }}</span>
              <span v-else class="image-info">Seleccione una empresa</span>
            </div>
            <div class="image-container">
              <img v-if="logoVisible && !logoError" :key="logoVisible" :src="logoVisible"
                alt="Logo de la empresa seleccionada" class="imagen-preview" @error="marcarErrorLogo" />
              <div v-else class="logo-vacio">
                <i class="pi pi-image"></i>
                <span>{{ logoError ? 'No se pudo cargar el logo' : 'Sin logo registrado' }}</span>
              </div>
            </div>
            <small v-if="empresaSeleccionada && empresaSeleccionada.logo_legacy && !imagenTemporal" class="logo-nota">
              Logo anterior del sistema. Puedes guardarlo como logo propio sin subirlo otra vez.
            </small>
            <small v-if="!estadoInputs && logoFile" class="logo-nota">Archivo pendiente: {{ logoFile.name }}</small>
            <small v-else-if="!estadoInputs && adoptarLogoActual" class="logo-nota">Se guardará una copia independiente al actualizar.</small>
            <div v-if="!estadoInputs && empresaSeleccionada" class="image-actions">
              <input ref="inputLogo" type="file" accept="image/png,image/jpeg,image/webp" @change="seleccionarLogo" style="display: none;" />
              <Button :label="logoVisible ? 'Cambiar logo' : 'Registrar logo'" icon="pi pi-image" class="p-button-outlined p-button-info p-button-sm"
                style="width: 100%;" :disabled="isLoading" @click="abrirSelectorLogo" />
            </div>
            <Button v-if="!estadoInputs && empresaSeleccionada && empresaSeleccionada.logo_legacy && !logoFile"
              :label="adoptarLogoActual ? 'Logo actual seleccionado' : 'Guardar logo actual como propio'"
              icon="pi pi-check" class="p-button-outlined p-button-sm mt-2" style="width: 100%;"
              :disabled="isLoading || adoptarLogoActual" @click="seleccionarLogoActual" />
          </div>

          <!-- Sección Imagen de Fondo Login -->
          <div class="image-card">
            <div class="image-header">
              <h6>Fondo de login general</h6>
              <span class="image-info">Compartido por las empresas · JPG</span>
            </div>
            <div class="image-container">
              <img :key="fondoVisible" :src="fondoVisible" alt="Fondo Login" class="imagen-preview"
                @error="handleImageError" />
            </div>
            <div v-if="!estadoInputs && puedeEditarFondoGlobal" class="image-actions">
              <input ref="inputFondo" type="file" accept="image/png,image/jpeg,image/webp" @change="seleccionarFondo" style="display: none;" />
              <Button label="Cambiar fondo" icon="pi pi-image" class="p-button-outlined p-button-warning p-button-sm"
                style="width: 100%;" @click="abrirSelectorFondo" :disabled="isLoading" />
            </div>
          </div>
        </div>
      </div>

      <!-- Identidad visual general: independiente del formulario de empresa. -->
      <div v-if="puedeEditarFondoGlobal && estadoInputs" class="info-section logo-global-section">
        <h5 class="section-title">
          <i class="pi pi-image"></i> Logo principal del sistema
        </h5>
        <div class="logo-global-layout">
          <div class="image-container logo-global-preview">
            <img v-if="logoPrincipalUrl" :key="logoPrincipalUrl" :src="logoPrincipalUrl"
              alt="Logo principal actual" class="imagen-preview" />
          </div>
          <div class="logo-global-controls">
            <label class="formulario-field-label">Empresa del logo principal</label>
            <Dropdown v-model="logoPrincipalSeleccion" :options="arrayEmpresas" optionLabel="nombre"
              optionValue="id" placeholder="Seleccione una empresa" :disabled="isLoading || !!logoPrincipalError"
              class="dropdown-full" />
            <small class="logo-nota" v-if="logoPrincipalError">{{ logoPrincipalError }}</small>
            <small class="logo-nota" v-else-if="!logoPrincipalSincronizado">
              El logo principal necesita sincronizarse con la empresa seleccionada actualmente.
            </small>
            <small class="logo-nota">Se aplica al login, cabecera y reportes generales. No altera los logos de facturas ni notas de venta.</small>
            <Button label="Aplicar logo principal" icon="pi pi-check" class="btn-accion-principal btn-sm"
              :disabled="isLoading || !logoPrincipalSeleccion || !!logoPrincipalError" @click="guardarLogoPrincipal" />
          </div>
        </div>
      </div>

      <!-- Botones de Acción -->
      <div class="action-buttons" v-if="!estadoInputs">
        <Button label="Cancelar" icon="pi pi-times" class="p-button-danger p-button-sm btn-sm" @click="cancelarEdicion" :disabled="isLoading"
          style="flex: 1;" />
        <Button label="Actualizar" icon="pi pi-save" class="btn-accion-principal p-button-sm btn-sm" @click="actualizarEmpresa" :disabled="isLoading"
          style="flex: 1;" />
      </div>
    </Panel>
  </main>
</template>

<script>
import InputText from "primevue/inputtext";
import InputNumber from "primevue/inputnumber";
import RadioButton from "primevue/radiobutton";
import Button from "primevue/button";
import DataTable from "primevue/datatable";
import Column from "primevue/column";
import Panel from "primevue/panel";
import Swal from "sweetalert2";
import ToastService from 'primevue/toastservice';
import Toast from 'primevue/toast';
import Dropdown from 'primevue/dropdown';

export default {
  components: {
    Panel,
    InputText,
    InputNumber,
    RadioButton,
    Button,
    DataTable,
    Column,
    ToastService,
    Toast,
    Dropdown
  },
  data() {
    return {
      esControlSistema: false,
      puedeEditarFondoGlobal: false,
      logoPrincipalSeleccion: null,
      logoPrincipalUrl: null,
      logoPrincipalSincronizado: true,
      logoPrincipalError: null,
      logoUrl: null,
      logoError: false,
      adoptarLogoActual: false,
      fondoVersion: 0,
      versionImagenes: 0,

      mostrarInfo: false,
      arrayEmpresas: [],
      empresaSeleccionada: null,
      empresa_id: '',

      token_siat: "",
      razonSocial: "",
      isLoading: false,
      mostrarLabel: true,
      imagenTemporal: null,
      imagenFondoTemporal: null,
      logoFile: null,
      fondoFile: null,
      nombre: "",
      direccion: "",
      telefono: "",
      email: "",
      nit: 0,
      validEmail: null,
      monedaPrincipal: "",
      valorMaximoDescuento: "",
      tipoCambio1: "",
      tipoCambio2: "",
      tipoCambio3: "",
      licencia: "",
      errorEmpresa: 0,
      errorMostrarMsjEmpresa: [],
      estadoInputs: true,
      mostrarDivs: false,
    };
  },
  computed: {
    logoVisible() {
      return this.imagenTemporal || this.logoUrl;
    },
    fondoVisible() {
      return this.imagenFondoTemporal || '/img/BackLoginFarma.jpg' +
        (this.fondoVersion ? '?v=' + this.fondoVersion : '');
    },
  },
  methods: {
    buscarEmpresaPorId() {
      // Nunca aplicar una imagen pendiente sobre una empresa distinta.
      if (!this.estadoInputs || this.isLoading) {
        this.empresa_id = this.empresaSeleccionada ? this.empresaSeleccionada.id : '';
        return;
      }
      const empresa = this.arrayEmpresas.find(e => Number(e.id) === Number(this.empresa_id));
      if (empresa) this.cargarDatosEmpresa(empresa);
    },
    listarEmpresas() {
      const idAnterior = this.empresa_id;
      this.isLoading = true;
      return axios.get('/empresa/listar')
        .then(response => {
          this.arrayEmpresas = response.data.empresas || [];
          this.esControlSistema = !!response.data.esControlSistema;
          this.puedeEditarFondoGlobal = !!response.data.puedeEditarFondoGlobal;
          this.logoPrincipalError = response.data.logo_principal_error || null;
          this.cargarLogoPrincipal(response.data.logo_principal);
          const empresa = this.arrayEmpresas.find(e => Number(e.id) === Number(idAnterior)) ||
            this.arrayEmpresas[0];
          if (empresa) {
            this.cargarDatosEmpresa(empresa);
          } else {
            this.empresaSeleccionada = null;
            this.empresa_id = '';
            this.logoUrl = null;
            this.limpiarImagenesPendientes();
          }
        })
        .catch(() => {
          this.toastError('No se pudo cargar el listado de empresas.');
        })
        .finally(() => {
          this.isLoading = false;
        });
    },
    cargarLogoPrincipal(estado, actualizarVista = false) {
      if (!estado) return;
      const opcion = this.arrayEmpresas.find(e => Number(e.id) === Number(estado.idempresa));
      this.logoPrincipalSeleccion = opcion ? opcion.id : null;
      this.logoPrincipalUrl = estado.url || null;
      this.logoPrincipalSincronizado = !!estado.sincronizado;
      // Actualizar inmediatamente cabeceras e imágenes ya visibles que usan el logo fijo.
      // Las nuevas cargas deben incluir la versión (ver snippet Blade).
      if (actualizarVista && this.logoPrincipalUrl && typeof document !== 'undefined') {
        const nueva = new URL(this.logoPrincipalUrl, window.location.href);
        document.querySelectorAll('img[src]').forEach(img => {
          const actual = new URL(img.src, window.location.href);
          if (actual.origin === nueva.origin && actual.pathname === nueva.pathname) {
            img.src = nueva.href;
          }
        });
        // La cabecera utiliza el logo como background-image de navbar-brand.
        // Mantener tamaño, posición y demás reglas CSS de la plantilla.
        document.querySelectorAll('[data-logo-principal="background"]').forEach(el => {
          el.style.setProperty('background-image', 'url("' + nueva.href + '")', 'important');
        });
        // El favicon está fuera de #app; actualizar también la pestaña actual.
        document.querySelectorAll('link[data-logo-principal="favicon"]').forEach(el => {
          el.href = nueva.href;
        });
      }
    },
    guardarLogoPrincipal() {
      if (!this.puedeEditarFondoGlobal || !this.estadoInputs || this.isLoading || !this.logoPrincipalSeleccion || this.logoPrincipalError) return;
      const opcion = this.arrayEmpresas.find(e => Number(e.id) === Number(this.logoPrincipalSeleccion));
      if (!opcion || !opcion.logo_url) {
        this.toastWarning('Primero registre el logo de la empresa seleccionada.');
        return;
      }
      this.isLoading = true;
      return axios.post('/empresa/logo-principal', {idempresa: opcion.id})
        .then(response => {
          const datos = response.data || {};
          if (!datos.success || !datos.logo_principal) throw new Error('Respuesta inesperada.');
          this.cargarLogoPrincipal(datos.logo_principal, true);
          // Recargar las empresas: la empresa 1 puede haber adoptado automáticamente el logo anterior.
          return this.listarEmpresas().then(() => this.toastSuccess('Logo principal actualizado correctamente.'));
        })
        .catch(error => {
          const datos = error.response && error.response.data;
          this.toastError((datos && datos.message) || 'No se pudo actualizar el logo principal.');
        })
        .finally(() => { this.isLoading = false; });
    },
    cargarDatosEmpresa(empresa) {
      this.limpiarImagenesPendientes();
      this.empresaSeleccionada = Object.assign({}, empresa);
      this.empresa_id = empresa.id;
      this.nombre = empresa.nombre;
      this.direccion = empresa.direccion;
      this.telefono = empresa.telefono;
      this.email = empresa.email;
      this.nit = empresa.nit;
      this.licencia = empresa.licencia;
      this.razonSocial = empresa.razonSocial || '';
      this.token_siat = this.esControlSistema ? (empresa.token_siat || '') : '';
      this.logoUrl = empresa.logo_url || null;
      this.logoError = false;
      this.estadoInputs = true;
    },
    limpiarImagenesPendientes() {
      // Invalida lecturas asíncronas de archivos iniciadas para otra selección.
      this.versionImagenes++;
      this.logoFile = null;
      this.adoptarLogoActual = false;
      this.fondoFile = null;
      this.imagenTemporal = null;
      this.imagenFondoTemporal = null;
      this.logoError = false;
      if (this.$refs.inputLogo) this.$refs.inputLogo.value = '';
      if (this.$refs.inputFondo) this.$refs.inputFondo.value = '';
    },
    toastSuccess(mensaje) {
      this.$toast.add({
        severity: "success",
        summary: "Éxito",
        detail: mensaje,
        life: 2000,
      });
    },
    toastError(mensaje) {
      this.$toast.add({
        severity: "error",
        summary: "Error",
        detail: mensaje,
        life: 2000,
      });
    },
    toastWarning(mensaje) {
      this.$toast.add({
        severity: "warn",
        summary: "Advertencia",
        detail: mensaje,
        life: 2000,
      });
    },
    toastInfo(mensaje) {
      this.$toast.add({
        severity: "info",
        summary: "Información",
        detail: mensaje,
        life: 2000,
      });
    },
    handleResize() {
      this.mostrarLabel = window.innerWidth > 768; // cambia según breakpoint deseado
    },
    handleImageError(event) {
      // Manejo de errores cuando la imagen no se encuentra
      event.target.style.opacity = "0.5";
    },
    marcarErrorLogo(event) {
      // Ignorar un evento de error de una imagen de otra empresa ya reemplazada.
      if (event && event.target && event.target.getAttribute('src') !== this.logoVisible) return;
      this.logoError = true;
    },
    abrirSelectorLogo() {
      if (!this.estadoInputs && !this.isLoading && this.$refs.inputLogo) {
        this.$refs.inputLogo.click();
      }
    },
    abrirSelectorFondo() {
      if (!this.estadoInputs && !this.isLoading && this.puedeEditarFondoGlobal && this.$refs.inputFondo) {
        this.$refs.inputFondo.click();
      }
    },
    seleccionarLogoActual() {
      if (this.estadoInputs || this.isLoading || !this.empresaSeleccionada ||
          !this.empresaSeleccionada.logo_legacy || this.logoFile) return;
      this.adoptarLogoActual = true;
      this.logoError = false;
    },
    seleccionarLogo(event) {
      this.seleccionarImagen(event, 'logo');
    },
    seleccionarFondo(event) {
      this.seleccionarImagen(event, 'fondo');
    },
    seleccionarImagen(event, tipo) {
      if (this.estadoInputs || this.isLoading || !this.empresaSeleccionada) return;
      if (tipo === 'fondo' && !this.puedeEditarFondoGlobal) return;
      const file = event.target.files && event.target.files[0];
      if (!file) return;
      const esLogo = tipo === 'logo';
      if (esLogo) this.adoptarLogoActual = false;
      const campoFile = esLogo ? 'logoFile' : 'fondoFile';
      const campoPreview = esLogo ? 'imagenTemporal' : 'imagenFondoTemporal';
      const maxMb = esLogo ? 5 : 10;
      if (!['image/png', 'image/jpeg', 'image/webp'].includes(file.type) || file.size > maxMb * 1024 * 1024) {
        this.toastWarning('Seleccione una imagen PNG, JPG o WebP de hasta ' + maxMb + ' MB.');
        this[campoFile] = null;
        this[campoPreview] = null;
        if (esLogo) this.logoError = false;
        event.target.value = '';
        return;
      }

      this[campoFile] = file;
      this[campoPreview] = null;
      if (esLogo) this.logoError = false;
      const empresaId = this.empresa_id;
      const version = this.versionImagenes;
      const vigente = () => version === this.versionImagenes &&
        Number(empresaId) === Number(this.empresa_id) && this[campoFile] === file &&
        !this.estadoInputs;
      const reader = new FileReader();
      reader.onload = e => {
        if (vigente()) this[campoPreview] = e.target.result;
      };
      reader.onerror = () => {
        if (!vigente()) return;
        this[campoFile] = null;
        this[campoPreview] = null;
        this.toastError('No se pudo leer la imagen seleccionada.');
      };
      reader.readAsDataURL(file);
    },
    cancelarEdicion() {
      if (this.isLoading) return;
      const empresa = this.arrayEmpresas.find(e => Number(e.id) === Number(this.empresa_id));
      if (empresa) this.cargarDatosEmpresa(empresa);
      else {
        this.limpiarImagenesPendientes();
        this.estadoInputs = true;
      }
    },
    validateEmail() {
      const regex = /^[^\s@]+@[^\s@]+\.[^\s@]+$/;
      this.validEmail = regex.test(this.email);
    },
    estadoCampos() {
      if (this.empresaSeleccionada && !this.isLoading) this.estadoInputs = false;
    },
    actualizarEmpresa() {
      if (this.isLoading || this.estadoInputs || !this.empresaSeleccionada) return;
      if (Number(this.empresaSeleccionada.id) !== Number(this.empresa_id)) {
        this.toastError('La empresa seleccionada cambió. Cancele y vuelva a editar.');
        return;
      }
      if (this.validarEmpresa()) return;
      this.isLoading = true;
      const idGuardado = this.empresaSeleccionada.id;
      const formData = new FormData();
      formData.append('id', idGuardado);
      formData.append('nombre', this.nombre);
      formData.append('direccion', this.direccion);
      formData.append('telefono', this.telefono);
      formData.append('email', this.email);
      formData.append('nit', this.nit);
      // Solo el usuario de control del sistema envía los campos fiscales restringidos.
      if (this.esControlSistema) {
        formData.append('razonSocial', this.razonSocial);
        formData.append('token_siat', this.token_siat);
      }
      if (this.logoFile) formData.append('logo', this.logoFile);
      else if (this.adoptarLogoActual) formData.append('adoptar_logo_actual', '1');
      if (this.fondoFile && this.puedeEditarFondoGlobal) formData.append('backLoginFarma', this.fondoFile);

      return axios.post('/empresa/actualizar', formData)
        .then(response => {
          const datos = response.data || {};
          const empresa = datos.empresa;
          if (!datos.success || !empresa || Number(empresa.id) !== Number(idGuardado)) {
            throw new Error('Respuesta inesperada de la actualización.');
          }
          const indice = this.arrayEmpresas.findIndex(e => Number(e.id) === Number(idGuardado));
          if (indice >= 0) this.arrayEmpresas.splice(indice, 1, empresa);
          this.cargarDatosEmpresa(empresa);
          this.cargarLogoPrincipal(datos.logo_principal, true);
          if (datos.fondo_actualizado) this.fondoVersion = Date.now();
          if (datos.advertencia) this.toastWarning(datos.advertencia);
          else this.toastSuccess('Empresa actualizada correctamente.');
        })
        .catch(error => {
          const datos = error.response && error.response.data;
          let mensaje = (datos && datos.message) || 'No se pudo actualizar la empresa.';
          if (datos && datos.errors) {
            const campo = Object.keys(datos.errors)[0];
            if (campo && datos.errors[campo][0]) mensaje = datos.errors[campo][0];
          }
          this.toastError(mensaje);
        })
        .finally(() => {
          this.isLoading = false;
        });
    },
    validarEmpresa() {
      this.errorEmpresa = 0;
      this.errorMostrarMsjEmpresa = [];

      if (!this.nombre) {
        this.errorMostrarMsjEmpresa.push(
          "El nombre de la empresa no puede estar vacío."
        );
        Swal.fire({
          title: "ALERTA",
          text: "El nombre no puede estar vacío",
          icon: "warning"
        });
      }
      if (!this.direccion) {
        this.errorMostrarMsjEmpresa.push(
          "La direccion de la empresa no puede estar vacío."
        );
        Swal.fire({
          title: "ALERTA",
          text: "La dirección no puede estar vacía",
          icon: "warning"
        });
      }
      if (!this.telefono) {
        this.errorMostrarMsjEmpresa.push(
          "El telefono de la empresa no puede estar vacío."
        );
        Swal.fire({
          title: "ALERTA",
          text: "El teléfono no puede estar vacío",
          icon: "warning"
        });
      }
      if (!this.email) {
        this.errorMostrarMsjEmpresa.push(
          "El email de la empresa no puede estar vacío."
        );
        Swal.fire({
          title: "ALERTA",
          text: "El gmail no puede estar vacío",
          icon: "warning"
        });
      }
      if (!this.nit) {
        this.errorMostrarMsjEmpresa.push(
          "El NIT de la empresa no puede estar vacío."
        );
        Swal.fire({
          title: "ALERTA",
          text: "El Nit no puede estar vacío",
          icon: "warning"
        });
      }
      if (this.esControlSistema && !this.razonSocial) {
        this.errorMostrarMsjEmpresa.push(
          "La razón social de la empresa no puede estar vacía."
        );
        Swal.fire({
          title: "ALERTA",
          text: "La razón social no puede estar vacía",
          icon: "warning"
        });
      }
      if (this.esControlSistema && !this.token_siat) {
        this.errorMostrarMsjEmpresa.push(
          "El token de facturación no puede estar vacío."
        );
        Swal.fire({
          title: "ALERTA",
          text: "El token no puede estar vacío",
          icon: "warning"
        });
      }
      if (this.errorMostrarMsjEmpresa.length) this.errorEmpresa = 1;
      return this.errorEmpresa;
    },
  },
  mounted() {
    this.handleResize();
    window.addEventListener("resize", this.handleResize);
    this.listarEmpresas();
  },
  beforeDestroy() {
    window.removeEventListener("resize", this.handleResize);
    this.limpiarImagenesPendientes();
  },
};
</script>
<style scoped>
.logo-global-section { margin: 1rem 0; }
.logo-global-layout { display: flex; align-items: center; flex-wrap: wrap; gap: 1rem; }
.logo-global-preview { flex: 0 1 180px; min-height: 100px; }
.logo-global-controls { display: flex; flex-direction: column; gap: .6rem; flex: 1 1 260px; max-width: 520px; }

.required-field {
  display: block;
  font-size: 0.85rem;
  font-weight: 600;
  color: #374151;
  margin-bottom: 4px;
}

.required-icon {
  color: #e74c3c;
  font-size: 1rem;
  font-weight: bold;
  margin-right: 0.2rem;
}

/* 🔹 Estilo más pequeño para todos los Toasts */
.p-toast {
  width: 300px !important;
  /* más angosto */
  font-size: 0.75rem !important;
  /* texto más pequeño */
}

.p-toast-message {
  padding: 0.6rem 0.8rem !important;
  /* menos espacio interno */
  border-radius: 6px !important;
}

.p-toast-message-content {
  gap: 0.4rem !important;
  /* reduce separación entre ícono y texto */
}

.p-toast-message-text {
  line-height: 1.2;
}

.p-toast-summary {
  font-weight: 600;
  font-size: 0.85rem !important;
}

.p-toast-detail {
  font-size: 0.8rem !important;
  opacity: 0.9;
}

/* 🔹 Ícono más pequeño */
.p-toast-icon {
  font-size: 1rem !important;
}

/* 🔹 Márgenes y posición */
.p-toast-top-right {
  top: 1rem !important;
  right: 1rem !important;
}

/* Estilosde Inputs text, number, dropdown y calendario*/
.dropdown-full {
  width: 100% !important;
  font-size: 0.8rem;
  border-radius: 6px;
  box-sizing: border-box;
}

.dropdown-full>>>.p-dropdown-label {
  padding: 6px 8px !important;
  font-size: 0.8rem;
}

.dropdown-full>>>.p-dropdown-trigger {
  width: 2rem !important;
}

.dropdown-full>>>.p-dropdown {
  border: 1px solid #ccc;
  transition: border 0.2s;
}

.dropdown-full>>>.p-dropdown.p-focus {
  border-color: #0ea5e9;
  box-shadow: 0 0 0 0.15rem rgba(14, 165, 233, 0.25);
}

.dropdown-full>>>.p-dropdown-panel .p-dropdown-item {
  font-size: 0.8rem !important;
  padding: 6px 10px !important;
  min-height: auto !important;
}

/* 🔹 Input principal (Buscar Producto) */
.input-full {
  width: 100%;
  font-size: 0.8rem;
  padding: 6px 8px;
  border-radius: 6px 0 0 6px;
  box-sizing: border-box;
}

/* Ajuste para InputText de PrimeVue */
.input-full>>>.p-inputtext {
  width: 100% !important;
  font-size: 0.8rem;
  padding: 6px 8px;
  border-radius: 6px 0 0 6px;
}

/* 🔹 Botones pequeños */
.btn-sm {
  font-size: 0.8rem;
  padding: 0.4rem 0.7rem;
  border-radius: 6px;
  line-height: 1.1;
}

.btn-sm .pi {
  font-size: 0.75rem;
  margin-right: 4px;
}

/* 🔹 Botones pequeños inputs */
.btn-sm-input {
  font-size: 0.8rem;
  padding: 0.5rem 0.9rem;
  border-radius: 6px;
  line-height: 1.1;
}

.btn-sm-input .pi {
  font-size: 0.65rem;
  margin-right: 4px;
}

/* Panel Content Spacing */
>>>.p-panel .p-panel-content {
  padding: 2rem;
}

>>>.p-panel .p-panel-header {
  padding: 0.75rem 1rem;
  border-bottom: none;
  color: white;
}

>>>.p-panel .p-panel-header .p-panel-title {
  font-weight: 600;
  color: white;
}

>>>.p-panel-title {
  color: white;
}

/* Secciones */
.info-section,
.images-section {
  margin-bottom: 2rem;
  padding: 1.5rem;
  background-color: #f8fafc;
  border-radius: 8px;
  border-left: 4px solid #8B0000;
}

.section-title {
  margin: 0 0 1.5rem 0;
  color: #1f2937;
  font-size: 1.1rem;
  font-weight: 600;
  display: flex;
  align-items: center;
  gap: 0.5rem;
}

.section-title i {
  color: #8B0000;
}

/* Grid de imágenes */
.images-grid {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(250px, 1fr));
  gap: 2rem;
  margin-bottom: 1rem;
}

.image-card {
  background: white;
  border-radius: 8px;
  padding: 1rem;
  box-shadow: 0 1px 3px rgba(0, 0, 0, 0.1);
  transition: box-shadow 0.3s ease, transform 0.3s ease;
}

.image-card:hover {
  box-shadow: 0 4px 12px rgba(0, 0, 0, 0.15);
  transform: translateY(-2px);
}

.image-header {
  margin-bottom: 1rem;
  border-bottom: 2px solid #e5e7eb;
  padding-bottom: 0.75rem;
}

.image-header h6 {
  margin: 0 0 0.25rem 0;
  color: #1f2937;
  font-size: 1rem;
  font-weight: 600;
}

.image-info {
  font-size: 0.75rem;
  color: #9ca3af;
  font-weight: 500;
}

.image-container {
  width: 100%;
  height: 250px;
  background: linear-gradient(135deg, #f5f7fa 0%, #c3cfe2 100%);
  border-radius: 6px;
  display: flex;
  align-items: center;
  justify-content: center;
  margin-bottom: 1rem;
  overflow: hidden;
  border: 2px dashed #d1d5db;
}

.imagen-preview {
  width: 100%;
  height: 100%;
  object-fit: contain;
  padding: 0.5rem;
}

.logo-vacio {
  display: flex;
  flex-direction: column;
  align-items: center;
  justify-content: center;
  gap: 0.65rem;
  color: #6b7280;
  font-size: 0.9rem;
}
.logo-vacio .pi {
  font-size: 2rem;
}
.logo-nota {
  display: block;
  color: #6b7280;
  margin-bottom: 0.6rem;
  overflow-wrap: anywhere;
}

.image-actions {
  display: flex;
  gap: 0.5rem;
}

.image-actions button {
  flex: 1;
}

/* Botones de acción */
.action-buttons {
  display: flex;
  justify-content: flex-end;
  gap: 1rem;
  margin-top: 2rem;
  padding-top: 1.5rem;
  border-top: 1px solid #e5e7eb;
}

.action-buttons button {
  min-width: 120px;
}

/* Loading overlay */
.loading-overlay {
  position: fixed;
  top: 0;
  left: 0;
  width: 100%;
  height: 100%;
  background-color: rgba(0, 0, 0, 0.5);
  display: flex;
  justify-content: center;
  align-items: center;
  z-index: 9999;
}

.loading-container {
  display: flex;
  flex-direction: column;
  align-items: center;
  background-color: rgba(0, 0, 0, 0.3);
  backdrop-filter: blur(5px);
  padding: 30px;
  border-radius: 15px;
}

.spinner {
  width: 80px;
  height: 80px;
  border: 4px solid rgba(255, 255, 255, 0.2);
  border-radius: 50%;
  border-top: 4px solid rgba(255, 255, 255, 0.9);
  animation: spin 1s linear infinite;
}

.loading-text {
  margin-top: 20px;
  color: rgba(255, 255, 255, 0.9);
  letter-spacing: 3px;
  font-size: 14px;
}

@keyframes spin {
  0% {
    transform: rotate(0deg);
  }

  100% {
    transform: rotate(360deg);
  }
}

/* Responsivo */
@media screen and (max-width: 768px) {
  >>>.p-panel .p-panel-content {
    padding: 1.5rem;
  }

  .images-grid {
    grid-template-columns: 1fr;
    gap: 1.5rem;
  }

  .image-container {
    height: 200px;
  }

  .action-buttons {
    flex-direction: column;
  }

  .info-section,
  .images-section {
    padding: 1rem;
  }

  .section-title {
    font-size: 1rem;
  }
}

/* Estilos para inputs deshabilitados */
>>>.p-inputtext:disabled {
  background-color: #f3f4f6;
  color: #6b7280;
}

/* Estilos adicionales para mejor UX */
>>>.p-button {
  transition: all 0.3s ease;
}

>>>.p-button:hover {
  transform: translateY(-1px);
}

>>>.p-button-outlined.p-button-info:hover,
>>>.p-button-outlined.p-button-warning:hover {
  background-color: rgba(102, 126, 234, 0.1);
}
/* =====================================================
   HEADER DE PANEL CON ACCIONES
   ===================================================== */

.panel-header-actions {
    position: relative;

    display: flex;
    align-items: center;
    justify-content: space-between;

    width: 100%;
    min-height: 32px;
}

/* Parte izquierda: icono + título */
.panel-header-left {
    display: flex;
    align-items: center;
    gap: 9px;

    height: 32px;
}

/* Icono */
.panel-header-left .panel-icon {
    width: 30px;
    height: 30px;

    display: inline-flex !important;
    align-items: center !important;
    justify-content: center !important;

    flex-shrink: 0;

    background: #d32f2f;
    color: #ffffff;

    border-radius: 7px;

    font-size: 14px;
    line-height: 1 !important;

    padding: 0 !important;
    margin: 0 !important;
}

/* Centrado del icono PrimeIcons */
.panel-header-left .panel-icon::before {
    display: block;
    line-height: 1 !important;
    margin: 0 !important;
}

/* Título */
.panel-header-left .panel-title {
    margin: 0;

    color: #303030;

    font-size: 14px;
    font-weight: 700;

    line-height: 30px;
    letter-spacing: 0.4px;
}

/* Línea verde */
.panel-header-actions::after {
    content: "";

    position: absolute;

    left: 0;
    bottom: -5px;

    width: 30px;
    height: 3px;

    background: #2e7d32;

    border-radius: 3px;
}

/* Botón de acción */
.panel-action-button {
    height: 30px !important;
    min-height: 30px !important;

    display: inline-flex !important;
    align-items: center !important;
    justify-content: center !important;

    padding: 0 10px !important;

    font-size: 13px !important;
}

/* ============================================================
   CAMPOS
   ============================================================ */

.formulario-field {
    width: 100%;
    min-width: 0;
}

.formulario-field-label {
    display: flex;
    align-items: center;
    gap: 5px;

    margin-bottom: 7px;

    font-size: 12px;
    font-weight: 600;

    color: #374151;
}

.formulario-field-label i {
    font-size: 12px;
    color: #64748b;
}

.formulario-field-help {
    display: block;

    margin-top: 5px;

    font-size: 10px;
    line-height: 1.3;

    color: #94a3b8;
}

.campo-required {
    color: #dc2626;
    font-weight: 700;
}

.campo-opcional {
    margin-left: 4px;

    font-size: 9px;
    font-weight: 400;

    color: #94a3b8;
}

</style>