<template>
  <main class="main">
    <Toast :breakpoints="{ '920px': { width: '100%', right: '0', left: '0' } }" style="padding-top: 10px;"
      appendTo="body" :baseZIndex="99999"></Toast>
    <div class="loading-overlay" v-if="isLoading">
      <div class="loading-container">
        <div class="spinner"></div>
        <div class="loading-text">LOADING...</div>
      </div>
    </div>
    <Panel>
      <template #header>
        <div class="panel-header">
          <i class="pi pi-bars panel-icon"></i>
          <h4 class="panel-title">CATEGORIAS</h4>
        </div>
      </template>
      <div class="info-tip">
        <i class="pi pi-info-circle"></i>
        <span>
          Filtre el nombre de las categorías, edite y registre nuevas categorías.
        </span>
      </div>
      <div class="empresa-fiscal-bar">
        <div class="empresa-fiscal-selector">
          <label for="empresaSiat">Empresa / NIT</label>
          <select id="empresaSiat" class="form-control" v-model="idempresa"
            :disabled="Number(idrol) !== 4 || modal || isLoading"
            @change="cambiarEmpresa">
            <option v-for="empresa in arrayEmpresa" :key="empresa.id" :value="Number(empresa.id)">
              {{ empresa.nombre }} | NIT: {{ empresa.nit }}
            </option>
          </select>
        </div>
        <div class="empresa-fiscal-resumen">
          <span><strong>{{ categoriasPendientes }}</strong> pendientes de configurar</span>
          <Button v-if="Number(idrol) === 4 && idEmpresaOriginal && Number(idempresa) !== Number(idEmpresaOriginal)"
            label="Copiar coincidencias SIAT" icon="pi pi-copy" class="p-button-info p-button-sm"
            :disabled="isLoading || !idempresa" @click="copiarCoincidencias" />
        </div>
      </div>
      <div class="toolbar-container">
        <div class="search-bar">
          <span class="p-input-icon-left">
            <i class="pi pi-search" />
            <InputText type="text" placeholder="Texto a buscar" v-model="buscar" class="p-inputtext-sm input-full"
              @keyup="buscarlinea" />
          </span>
        </div>
        <div class="toolbar">
          <Button :label="mostrarLabel ? 'Limpiar' : ''" icon="pi pi-refresh" @click="limpiarBusqueda"
            class="p-button-warning p-button-sm btn-sm-input" :title="'Limpiar búsqueda'" />
          <Button v-if="puedeEditar" :label="mostrarLabel ? 'Nuevo' : ''" icon="pi pi-plus" @click="abrirModal('categoria', 'registrar')"
            class="p-button-secondary p-button-sm btn-sm-input" :title="'Registrar nueva categoría'" />
          <!--<Button :label="mostrarLabel ? 'Exportar' : ''" icon="pi pi-cloud-download" @click="cargarExcel"
            class="p-button-success p-button-sm" />-->
        </div>
      </div>
      <DataTable :value="arrayCategoria" class="p-datatable-sm p-datatable-gridlines tabla-pro"
        responsiveLayout="scroll" :paginator="true" :rows="13">
        <Column header="Opciones">
          <template #body="slotProps">
            <div class="d-flex align-items-center gap-1">
              <Button v-if="puedeEditar" icon="pi pi-pencil" class="p-button-warning btn-mini"
                @click="abrirModal('categoria', 'actualizar', slotProps.data)" :title="'Editar categoría'" />
            </div>
          </template>
        </Column>
        <Column field="nombre" header="Nombre"></Column>
        <Column header="Descripción">
          <template #body="slotProps">
            <div v-if="slotProps.data.descripcion === null" class="dato-no-registrado">
              <i class="pi pi-exclamation-triangle"></i>
              <span style="margin-left: 4px;">No registrado</span>
            </div>
            <span v-else>
              {{ slotProps.data.descripcion }}
            </span>
          </template>
        </Column>
        <Column field="actividadEconomica" header="Actividad Económica">
          <template #body="slotProps">
            <span v-if="slotProps.data.actividadEconomica">{{ slotProps.data.actividadEconomica }}</span>
            <span v-else class="estado-siat-pendiente">Pendiente</span>
          </template>
        </Column>
        <Column field="codigoProductoSin" header="Código Producto SIN">
          <template #body="slotProps">
            <span v-if="slotProps.data.codigoProductoSin">{{ slotProps.data.codigoProductoSin }}</span>
            <span v-else class="estado-siat-pendiente">Pendiente</span>
          </template>
        </Column>

      </DataTable>

      <Dialog :visible.sync="modal" modal :closable="false" @hide="cerrarModal" :containerStyle="dialogContainerStyle"
        class="responsive-dialog">

        <template #header>
          <div class="dialog-header">
            <i class="pi pi-book header-icon"></i>
            <span class="header-title">{{ tituloModal }}</span>
          </div>
        </template>

        <div class="p-fluid form-compact">
          <div class="empresa-modal-info">
            <strong>Configuración SIAT: {{ empresaActivaEtiqueta }}</strong>
            <small>Los datos generales de la categoría se comparten entre las empresas. Los códigos SIAT pertenecen solo a la empresa seleccionada.</small>
          </div>
          <div v-if="errorCatalogo" class="error-catalogo">
            {{ errorCatalogo }}
            <Button label="Reintentar" icon="pi pi-refresh" class="p-button-text p-button-sm"
              :disabled="cargandoCatalogo" @click="cargarCatalogos" />
          </div>
          <div v-if="cargandoCatalogo" class="catalogo-cargando">Consultando catálogos SIAT...</div>
          <div class="p-field input-container">
            <label for="nombre" class="label-input">
              <span class="text-required">*</span>
              Nombre de Categoría
            </label>
            <InputText id="nombre" v-model="nombre" required autofocus :class="{ 'input-error': nombreError }"
              @input="validarNombreEnTiempoReal" class="input-full" autocomplete="off" />
            <small class="p-error error-message" v-if="nombreError"><strong>{{ nombreError }}</strong></small>
          </div>
          <div class="p-field input-container">
            <label for="descripcion" class="optional-field">
              <i class="pi pi-info-circle optional-icon"></i>
              Descripción
              <span class="optional-tag">Opcional</span>
            </label>
            <InputText id="descripcion" v-model="descripcion" class="input-full" autocomplete="off" />
          </div>

          <div class="p-field input-container">
            <label for="nombre" class="label-input">
              <span class="text-required">*</span>
              Codigo Actividad Economica
            </label>
            <select v-model="codigoActividadEconomica" class="form-control"
              :disabled="cargandoCatalogo || !!errorCatalogo" @change="cambiarActividad"
              :class="{ 'input-error': codigoActividadEconomicaError }">
              <option value="" disabled>Seleccione su actividad económica</option>
              <option v-if="actividadExistenteNoDisponible" :value="String(codigoActividadEconomica)" disabled>
                {{ codigoActividadEconomica }} - No disponible en el catálogo
              </option>
              <option v-for="actividadEconomica in arrayActividadEconomica" :key="actividadEconomica.codigoCaeb"
                :value="String(actividadEconomica.codigoCaeb)">
                {{ actividadEconomica.codigoCaeb }} - {{ actividadEconomica.descripcion }}
              </option>
            </select>
            <small class="p-error error-message" v-if="codigoActividadEconomicaError"><strong>{{ codigoActividadEconomicaError }}</strong></small>

          </div>

          <div class="p-field input-container">
            <label for="nombre" class="label-input">
              <span class="text-required">*</span>
              Codigo Producto SIN
            </label>

            <select v-model="codigoProductoServicio" class="form-control"
              :disabled="!codigoActividadEconomica || cargandoCatalogo || !!errorCatalogo"
              :class="{ 'input-error': codigoProductoSinError }">
              <option value="" disabled>Seleccione el código SIN</option>
              <option v-if="productoExistenteNoDisponible" :value="String(codigoProductoServicio)" disabled>
                {{ codigoProductoServicio }} - No disponible para esta actividad
              </option>
              <option v-for="productoServicio in productosFiltrados" :key="productoServicio.codigoProducto"
                :value="String(productoServicio.codigoProducto)">
                {{ productoServicio.codigoProducto }} - {{ productoServicio.descripcionProducto }}
              </option>
            </select>
            <small class="p-error error-message" v-if="codigoProductoSinError"><strong>{{ codigoProductoSinError }}</strong></small>

          </div>
        </div>

        <template #footer>
          <Button label="Cancelar" icon="pi pi-times" class="p-button-danger p-button-sm btn-sm"
            @click="cerrarModal()" />
          <Button v-if="tipoAccion === 1" label="Guardar" icon="pi pi-check" class="p-button-success p-button-sm btn-sm"
            @click="registrarCategoria()" :disabled="isLoading || cargandoCatalogo || !!errorCatalogo" />
          <Button v-if="tipoAccion === 2" label="Actualizar" icon="pi pi-check"
            class="p-button-warning p-button-sm btn-sm" @click="actualizarCategoria()" :disabled="isLoading || cargandoCatalogo || !!errorCatalogo" />
        </template>
      </Dialog>

      <Dialog :visible.sync="importar" modal :header="'Importar Industrias'" :closable="true">
        <FileUpload @select="onFileSelect" :showUploadButton="false" chooseLabel="Seleccionar" cancelLabel="Cancelar"
          :customUpload="true" :multiple="false" accept=".xls,.xlsx,.csv" :maxFileSize="1000000">
          <template #empty>
            <p>Arrastra y suelta archivos aquí o haz clic para seleccionar.</p>
          </template>
        </FileUpload>
        <template #footer>
          <Button label="Subir archivo" icon="pi pi-upload" class="p-button-help btn-sm" @click="uploadFile"
            style="margin-top: 1.5rem;" />
        </template>
      </Dialog>
    </Panel>
  </main>
</template>

<script>
import Dialog from "primevue/dialog";
import Panel from "primevue/panel";
import DataTable from "primevue/datatable";
import Column from "primevue/column";
import Button from "primevue/button";
import FileUpload from "primevue/fileupload";
import InputText from "primevue/inputtext";
import InputNumber from "primevue/inputnumber";
import ToastService from 'primevue/toastservice';
import Toast from 'primevue/toast';
import axios from "axios";
import Swal from "sweetalert2";
import Tooltip from 'primevue/tooltip';
export default {
  components: {
    DataTable,
    Column,
    Button,
    FileUpload,
    InputText,
    Panel,
    Dialog,
    InputNumber,
    ToastService,
    Toast
  }, directives: {
    'tooltip': Tooltip
  },
  data() {
    return {
      mostrarLabel: true,
      isLoading: false,
      modal: false,
      tituloModal: "",
      tipoAccion: 1,
      nombre: "",
      descripcion: "",
      nombreError: "",
      descripcionError: "",
      codigoError: "",
      arrayCategoria: [],
      arrayEmpresa: [],
      idempresa: null,
      nitEmpresa: "",
      idEmpresaOriginal: null,
      cargandoCatalogo: false,
      errorCatalogo: "",
      secuenciaCatalogo: 0,
      secuenciaListado: 0,
      searchTimeout: null,
      categoria_id: null,
      criterio: "nombre",
      buscar: "",
      modalImportar: 0,
      showUpload: false,
      importar: false,
      archivo: null,
      movil: "9",
      arrayProductoServicio: [],
      arrayActividadEconomica: [],
      codigoActividadEconomica: "",
      codigoProductoServicio: "",
       codigoProductoSin: "",
      codigoProductoSinError: "",
      codigoActividadEconomicaError: "",
      idrol: null,
    };
  },
  computed: {
    puedeEditar() {
      return [1, 4].includes(Number(this.idrol));
    },
    empresaActivaEtiqueta() {
      const empresa = this.arrayEmpresa.find(e => Number(e.id) === Number(this.idempresa));
      return empresa ? empresa.nombre + " | NIT: " + empresa.nit : "";
    },
    categoriasPendientes() {
      return this.arrayCategoria.filter(c => !c.actividadEconomica || !c.codigoProductoSin ||
        String(c.actividadEconomica) === "0" || String(c.codigoProductoSin) === "0").length;
    },
    actividadExistenteNoDisponible() {
      return !this.cargandoCatalogo && !!this.codigoActividadEconomica &&
        !this.arrayActividadEconomica.some(a => String(a.codigoCaeb) === String(this.codigoActividadEconomica));
    },
    productoExistenteNoDisponible() {
      return !this.cargandoCatalogo && !!this.codigoProductoServicio &&
        !this.productosFiltrados.some(p => String(p.codigoProducto) === String(this.codigoProductoServicio));
    },
    productosFiltrados() {
      if (!this.codigoActividadEconomica || this.codigoActividadEconomica == 0) {
        return [];
      }

      return this.arrayProductoServicio.filter(
        p =>
          String(p.codigoActividad) ===
          String(this.codigoActividadEconomica)
      );
    },
    isMobile() {
      return window.innerWidth <= 768;
    },
    dialogContainerStyle() {
      if (window.innerWidth <= 480) {
        return { width: "95vw", maxWidth: "95vw", margin: "0 auto" };
      } else if (window.innerWidth <= 768) {
        return { width: "90vw", maxWidth: "90vw", margin: "0 auto" };
      } else if (window.innerWidth <= 1024) {
        return { width: "85vw", maxWidth: "900px", margin: "0 auto" };
      } else {
        return { width: "800px", maxWidth: "90vw", margin: "0 auto" };
      }
    },
  },
  watch: {
    codigoActividadEconomica(valor) {
      if (valor && valor != 0) {
        this.codigoActividadEconomicaError = "";
      }
    },

    codigoProductoServicio(valor) {
      if (valor && valor != 0) {
        this.codigoProductoSinError = "";
      }
    },
  },
  methods: {
    async limpiarBusqueda() {
      try {
        this.buscar = ""; // Limpiar input

        this.isLoading = true;

        await this.listarCategoria(1, "", "");
        this.toastSuccess("Búsqueda limpiada. Mostrando todos los registros.");

        setTimeout(() => {
          this.isLoading = false;
        }, 500);

      } catch (error) {
        console.error("Error al limpiar búsqueda:", error);
        this.isLoading = false;
      }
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
    vistamovil() {
      if (this.isMobile) {
        this.movil = "7";
      }
    },
    async buscarlinea() {
      try {
        if (this.searchTimeout) {
          clearTimeout(this.searchTimeout);
        }

        this.searchTimeout = setTimeout(async () => {
          this.isLoading = true; // Activar loading
          await this.listarCategoria(1, this.buscar);
          setTimeout(() => {
            this.isLoading = false; // Desactivar loading
          }, 500);
        }, 300);
      } catch (error) {
        console.error("Error en la búsqueda:", error);
        this.isLoading = false;
      }
    },
    onFileSelect(event) {
      this.archivo = event.files[0];
    },
    async uploadFile() {
      if (!this.archivo) {
        console.error("No file selected");
        return;
      }
      try {
        this.isLoading = true; // Activar loading

        const tempForm = document.createElement("form");
        tempForm.id = "mainFormUsers";
        const fileInput = document.createElement("input");
        fileInput.type = "file";
        fileInput.name = "select_users_file";
        tempForm.appendChild(fileInput);

        const dataTransfer = new DataTransfer();
        dataTransfer.items.add(this.archivo);
        fileInput.files = dataTransfer.files;
        const formData = new FormData(tempForm);

        await axios.post("/linea/import_excel", formData);
        this.toastSuccess("Lista de Linea importada correctamente.");
        this.cerrarModalImportar();
        await this.listarCategoria(1, "", "nombre");

      } catch (error) {
        console.error("Error al importar:", error);
        Swal.fire("Error", "No se pudo importar el archivo", "error");
      } finally {
        this.isLoading = false; // Desactivar loading
      }
    },
    showUploadDialog() {
      this.importar = true;
    },
    cargarExcel() {
      window.open("/linea/exportexcel", "_blank");
    },
    validarNombreEnTiempoReal() {
      if (!this.nombre.trim()) {
        this.nombreError = "El nombre de la linea no puede estar vacío.";
      } else {
        this.nombreError = "";
      }
    },

    async registrarCategoria() {
      if (this.validarCategoria()) {
        return;
      }

      try {
        this.isLoading = true;
        let me = this;

        const respuesta = await axios.post("/categoria/registrar", {
          idempresa: this.idempresa,
          nombre: this.nombre,
          descripcion: this.descripcion,
          codigoProductoSin: this.codigoProductoServicio,
          actividadEconomica: this.codigoActividadEconomica,
          tipo_categoria: "M"
        });

        me.cerrarModal();
        await me.listarCategoria(1, me.buscar, "nombre");

        if (respuesta.data.ya_existia) {
          this.toastWarning("La categoría ya existe. Edítela para configurar el NIT elegido.");
        } else {
          this.toastSuccess("La categoría fue registrada correctamente.");
        }

      } catch (error) {
        console.error(error);

        // 🔴 TOAST DE ERROR
        this.toastError(this.mensajeApi(error, "No se pudo registrar la categoría."));

      } finally {
        this.isLoading = false;
      }
    },

    validarCategoria() {
      let hasError = false;
      this.codigoProductoSinError = "";
      this.codigoActividadEconomicaError = "";
      this.descripcionError = "";
      this.nombreError = "";

      // Validar descripción (opcional)
      if (this.descripcion && this.descripcion.length > 255) {
        this.descripcionError = "La descripción no puede exceder 255 caracteres.";
        hasError = true;
      }

      if (!this.arrayActividadEconomica.some(a => String(a.codigoCaeb) === String(this.codigoActividadEconomica))) {
        this.codigoActividadEconomicaError = "Seleccione una actividad válida para esta empresa.";
        hasError = true;
      }
      if (!this.productosFiltrados.some(p => String(p.codigoProducto) === String(this.codigoProductoServicio))) {
        this.codigoProductoSinError = "Seleccione un producto válido de esta actividad.";
        hasError = true;
      }
      if (this.cargandoCatalogo || this.errorCatalogo || !this.idempresa) {
        hasError = true;
      }

      // Validar nombre
      if (!this.nombre || !this.nombre.trim()) {
        this.nombreError = "El nombre de la categoría no puede estar vacío.";
        hasError = true;
      }

      // 🔥 Si hay cualquier error → mostrar toast GENERAL una sola vez
      if (hasError) {
        this.toastWarning("Por favor verifique los campos marcados en rojo.");
      }

      return hasError;
    },

    async actualizarCategoria() {
      if (this.validarCategoria()) {
        return;
      }

      try {
        this.isLoading = true;
        let me = this;

        await axios.put("/categoria/actualizar", {
          idempresa: this.idempresa,
          nombre: this.nombre,
          descripcion: this.descripcion,
          codigoProductoSin: this.codigoProductoServicio,
          actividadEconomica: this.codigoActividadEconomica,
          id: this.categoria_id,
        });

        me.cerrarModal();
        await me.listarCategoria(1, me.buscar, "nombre");

        // 🟢 TOAST DE ÉXITO
        this.toastSuccess("La categoría fue actualizada correctamente.");

      } catch (error) {
        console.error(error);

        // 🔴 TOAST DE ERROR
        this.toastError(this.mensajeApi(error, "No se pudo actualizar la categoría."));

      } finally {
        this.isLoading = false;
      }
    },

    mensajeApi(error, alternativo) {
      const respuesta = error.response;
      if (respuesta && respuesta.data && [401, 403, 404, 422, 502].includes(respuesta.status)) {
        return respuesta.data.message || alternativo;
      }
      return alternativo;
    },
    async listarCategoria(page, buscar, criterio = "nombre") {
      const secuencia = ++this.secuenciaListado;
      try {
        const response = await axios.get("/categorianewview", {
          params: { page, buscar, criterio, idempresa: this.idempresa }
        });
        if (secuencia !== this.secuenciaListado) return;

        const respuesta = response.data;
        this.arrayCategoria = respuesta.categorias || [];
        this.arrayEmpresa = respuesta.empresas || [];
        this.idrol = respuesta.idrol;
        this.idempresa = Number(respuesta.idempresa);
        this.nitEmpresa = String(respuesta.nit_empresa || "");
        this.idEmpresaOriginal = respuesta.idempresa_original ? Number(respuesta.idempresa_original) : null;
      } catch (error) {
        if (secuencia !== this.secuenciaListado) return;
        this.arrayCategoria = [];
        this.toastError(this.mensajeApi(error, "No se pudieron cargar las categorías."));
      }
    },
    async cambiarEmpresa() {
      this.arrayCategoria = [];
      this.nitEmpresa = "";
      this.arrayActividadEconomica = [];
      this.arrayProductoServicio = [];
      ++this.secuenciaCatalogo;
      this.isLoading = true;
      try {
        await this.listarCategoria(1, this.buscar, this.criterio);
      } finally {
        this.isLoading = false;
      }
    },
    cambiarActividad() {
      this.codigoProductoServicio = "";
      this.codigoProductoSinError = "";
    },
    async cargarCatalogos() {
      const secuencia = ++this.secuenciaCatalogo;
      this.cargandoCatalogo = true;
      this.errorCatalogo = "";
      this.arrayActividadEconomica = [];
      this.arrayProductoServicio = [];

      try {
        const params = { idempresa: this.idempresa };
        const respuestas = await Promise.all([
          axios.get("/categoria/consultaActividadEconomica", { params }),
          axios.get("/categoria/consultaProductosServicios", { params }),
        ]);
        if (secuencia !== this.secuenciaCatalogo) return;
        this.arrayActividadEconomica = respuestas[0].data.RespuestaListaActividades.listaActividades || [];
        this.arrayProductoServicio = respuestas[1].data.RespuestaListaProductos.listaCodigos || [];
        if (!Array.isArray(this.arrayActividadEconomica) || !Array.isArray(this.arrayProductoServicio)) {
          throw new Error("Formato de catálogo inválido");
        }
      } catch (error) {
        if (secuencia !== this.secuenciaCatalogo) return;
        this.errorCatalogo = this.mensajeApi(error, "No se pudieron consultar los catálogos SIAT del NIT elegido.");
      } finally {
        if (secuencia === this.secuenciaCatalogo) this.cargandoCatalogo = false;
      }
    },
    async copiarCoincidencias() {
      if (Number(this.idrol) !== 4 || !this.idempresa || !this.idEmpresaOriginal || Number(this.idempresa) === Number(this.idEmpresaOriginal)) return;
      const empresa = this.idempresa;
      const resultado = await Swal.fire({
        title: "¿Copiar homologaciones compatibles?",
        text: "Se copiarán solo las combinaciones completas de actividad y producto válidas en el nuevo catálogo. No se reemplazarán configuraciones existentes.",
        icon: "question",
        showCancelButton: true,
        confirmButtonText: "Copiar coincidencias",
        cancelButtonText: "Cancelar",
      });
      if (!resultado.value) return;
      this.isLoading = true;
      try {
        const respuesta = await axios.post("/categoria/copiarConfiguracionSiat", { idempresa: empresa });
        const r = respuesta.data;
        await this.listarCategoria(1, this.buscar, this.criterio);
        await Swal.fire({
          title: "Configuraciones copiadas",
          text: r.copiadas + " copiadas, " + r.ya_configuradas + " ya configuradas y " + r.pendientes + " pendientes de revisión.",
          icon: "success",
        });
      } catch (error) {
        this.toastError(this.mensajeApi(error, "No se pudieron copiar las coincidencias."));
      } finally {
        this.isLoading = false;
      }
    },
    async desactivarCategoria(id) {
      try {
        const result = await Swal.fire({
          title: "¿Está seguro de desactivar esta categoría?",
          icon: "warning",
          showCancelButton: true,
          confirmButtonColor: "#22c55e",
          cancelButtonColor: "#ef4444",
          confirmButtonText: "Aceptar!",
          cancelButtonText: "Cancelar",
          reverseButtons: true,
          customClass: {
            confirmButton: 'swal2-confirm-lineanew',
            cancelButton: 'swal2-cancel-lineanew'
          }
        });

        if (result.value) {
          this.isLoading = true; // Activar loading
          let me = this;
          await axios.put("/categoria/desactivar", { id: id });
          await me.listarCategoria(1, me.buscar);
          this.toastSuccess("El registro ha sido desactivado con éxito.");
        }
      } catch (error) {
        console.error(error);
        Swal.fire("ERROR AL DESACTIVAR LA CATEGORIA", "", "error");
      } finally {
        this.isLoading = false; // Desactivar loading
      }
    },
    async activarCategoria(id) {
      try {
        const result = await Swal.fire({
          title: "¿Está seguro de activar esta categoría?",
          icon: "warning",
          showCancelButton: true,
          confirmButtonColor: "#22c55e",
          cancelButtonColor: "#ef4444",
          confirmButtonText: "Aceptar!",
          cancelButtonText: "Cancelar",
          reverseButtons: true,
          customClass: {
            confirmButton: 'swal2-confirm-lineanew',
            cancelButton: 'swal2-cancel-lineanew'
          }
        });

        if (result.value) {
          this.isLoading = true; // Activar loading
          let me = this;
          await axios.put("/categoria/activar", { id: id });
          await me.listarCategoria(1, me.buscar);
          this.toastSuccess("El registro ha sido activado con éxito.");
        }
      } catch (error) {
        console.error(error);
        Swal.fire("ERROR AL ACTIVAR LA CATEGORIA", "", "error");
      } finally {
        this.isLoading = false; // Desactivar loading
      }
    },
    abrirModal(modelo, accion, data = {}) {
      if (!this.puedeEditar || !this.idempresa || modelo !== "categoria") {
        this.toastWarning("Esta acción solo está permitida para administradores.");
        return;
      }
      this.modal = true;
      this.nombreError = "";
      this.descripcionError = "";
      this.codigoProductoSinError = "";
      this.codigoActividadEconomicaError = "";
      this.tipoAccion = accion === "registrar" ? 1 : 2;
      this.tituloModal = this.tipoAccion === 1 ? "REGISTRAR CATEGORÍA" : "ACTUALIZAR CATEGORÍA";
      this.categoria_id = this.tipoAccion === 2 ? data.id : null;
      this.nombre = data.nombre || "";
      this.descripcion = data.descripcion || "";
      this.codigoProductoServicio = data.codigoProductoSin ? String(data.codigoProductoSin) : "";
      this.codigoActividadEconomica = data.actividadEconomica ? String(data.actividadEconomica) : "";
      this.cargarCatalogos();
    },
    cerrarModal() {
      ++this.secuenciaCatalogo;
      this.modal = false;
      this.cargandoCatalogo = false;
      this.errorCatalogo = "";
      this.tituloModal = "";
      this.nombre = "";
      this.descripcion = "";
      this.codigoProductoServicio = "";
      this.codigoActividadEconomica = "";
      this.nombreError = "";
      this.descripcionError = "";
      this.codigoProductoSinError = "";
      this.codigoActividadEconomicaError = "";
    },
    cerrarModalImportar() {
      this.importar = false;
    },
  },
  async mounted() {
    this.handleResize();
    window.addEventListener("resize", this.handleResize);
    try {
      this.isLoading = true; // Activar loading
      await Promise.all([
        this.listarCategoria(1, this.buscar, this.criterio),
      ]);
    } catch (error) {
      console.error("Error en la carga inicial:", error);
      Swal.fire("ERROR AL CARGAR LOS DATOS", "", "error");
    } finally {
      setTimeout(() => {
        this.isLoading = false; // Desactivar loading
      }, 500);
    }
  },
  beforeDestroy() {
    window.removeEventListener("resize", this.handleResize);
    if (this.searchTimeout) clearTimeout(this.searchTimeout);
    ++this.secuenciaCatalogo;
    ++this.secuenciaListado;
  },
};
</script>

<style scoped>
.empresa-fiscal-bar {
  display: flex;
  align-items: flex-end;
  flex-wrap: wrap;
  gap: 12px;
  background: #f6f8fa;
  border: 1px solid #dfe3e8;
  border-radius: 8px;
  padding: 12px;
  margin-bottom: 12px;
}
.empresa-fiscal-selector { flex: 1 1 280px; min-width: 200px; }
.empresa-fiscal-selector label { display: block; font-size: .8rem; font-weight: 600; margin-bottom: 4px; }
.empresa-fiscal-resumen { display: flex; align-items: center; flex-wrap: wrap; gap: 10px; font-size: .83rem; }
.estado-siat-pendiente { color: #925d00; background: #fff6d9; padding: 3px 7px; border-radius: 4px; font-size: .76rem; }
.empresa-modal-info { background: #f1f5f9; padding: 10px; margin-bottom: 12px; border-radius: 6px; }
.empresa-modal-info small { display: block; margin-top: 5px; color: #596777; }
.error-catalogo { background: #fff1f2; color: #9b1c1c; padding: 9px; margin-bottom: 10px; border-radius: 6px; }
.catalogo-cargando { color: #475569; font-size: .85rem; margin: 8px 0; }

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

/* 🔹 Botones pequeños */
.btn-sm {
  font-size: 0.8rem;
  padding: 0.3rem 0.7rem;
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

.info-tip {
  display: flex;
  align-items: center;
  gap: 8px;
  margin-bottom: 12px;
  padding: 8px 12px;
  background: #f8fafc;
  border: 1px solid #e2e8f0;
  border-radius: 8px;
  font-size: 12px;
  color: #475569;
}

.info-tip i {
  color: #3b82f6;
  font-size: 14px;
  flex-shrink: 0;
}

.dato-no-registrado {
  color: #b38a00;
  /* amarillo oscuro */
  font-weight: 600;
  display: flex;
  align-items: center;
}

.dato-no-registrado i {
  font-size: 1rem;
}

/* Estilo de tabla con scroll horizontal */
.tabla-pro {
  width: 100%;
  white-space: nowrap;
  /* evita salto de columnas */
  overflow-x: auto;
}

.tabla-pro .p-datatable-wrapper {
  overflow-x: auto;
}

.tabla-pro th,
.tabla-pro td {
  text-align: center;
  vertical-align: middle;
  font-size: 0.85rem;
  padding: 0.5rem;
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

/* Arreglar icono de lupa - Centrado perfecto */
.search-bar .p-input-icon-left {
  position: relative;
  width: 100%;
}

.search-bar .p-input-icon-left i {
  position: absolute;
  left: 0.75rem;
  top: 0;
  bottom: 0;
  margin: auto 0;
  height: 1rem;
  z-index: 2;
  color: #6c757d;
  pointer-events: none;
  display: flex;
  align-items: center;
  line-height: 1;
}

.search-bar .p-input-icon-left .p-inputtext {
  padding-left: 2.5rem !important;
  width: 100%;
}

.input-container {
  position: relative;
  padding-bottom: 20px;
  /* Aumentado de 8px a 12px para dar espacio al error */
  margin-bottom: 8px;
  /* Agregado margen inferior pequeño */
}

.input-container .p-inputtext {
  width: 100%;
  margin-bottom: 0;
  /* Eliminar margen inferior si existe */
}

.error-message {
  position: absolute;
  bottom: 2px;
  /* Ajustado para tener más espacio arriba del input */
  left: 0;
  font-size: 0.75rem;
  /* Tamaño de fuente más pequeño */
  margin-top: 0;
  /* Eliminado margen superior */
}

/* Panel Content Spacing */
>>>.p-panel .p-panel-content {
  padding: 1rem;
}

>>>.p-panel .p-panel-header {
  padding: 0.75rem 1rem;
  background: #f8fafc;
  border-bottom: 1px solid #e5e7eb;
}

>>>.p-panel .p-panel-header .p-panel-title {
  font-weight: 600;
}


/* Responsive Dialog Styles */
.responsive-dialog>>>.p-dialog {
  margin: 0.75rem;
  max-height: 90vh;
  overflow-y: auto;
}

.responsive-dialog>>>.p-dialog-content {
  overflow-x: auto;
  padding: 0.75rem 1rem;
  /* Reducido padding vertical */
}

.responsive-dialog>>>.p-dialog-header {
  padding: 0.75rem 1.5rem;
  /* Reducido padding vertical */
  font-size: 1.1rem;
}

.responsive-dialog>>>.p-dialog-footer {
  padding: 0.5rem 1.5rem;
  /* Reducido padding vertical */
  gap: 0.5rem;
  flex-wrap: wrap;
  justify-content: flex-end;
}

/* Toolbar Responsive - Mantener en una línea */
.toolbar-container {
  display: flex;
  justify-content: space-between;
  align-items: center;
  margin-bottom: 10px;
  gap: 0.75rem;
  flex-wrap: nowrap;
}

.toolbar {
  display: flex;
  align-items: center;
  justify-content: flex-end;
  gap: 10px;
  flex-shrink: 0;
}

.search-bar {
  flex-grow: 1;
  display: flex;
  align-items: center;
  justify-content: flex-start;
  min-width: 0;
  margin-right: 1rem;
}

/* Formulario compacto - Reducir espacios entre campos */
.form-compact>>>.p-field {
  margin-bottom: 0.25rem !important;
  /* Reducido de 0.5rem a 0.25rem */
}

>>>.p-fluid .p-field {
  margin-bottom: 0.25rem;
  /* Reducido de 0.5rem a 0.25rem */
}

/* Reducir padding del contenedor del diálogo */
.responsive-dialog>>>.p-dialog-content {
  padding: 0.75rem 1rem !important;
  /* Reducido padding vertical */
}

/* 🔹 Label obligatorio */
.label-input {
  display: block;
  font-size: 0.85rem;
  font-weight: 600;
  color: #374151;
  margin-bottom: 4px;
}

.text-required {
  color: #dc2626;
  /* rojo */
  font-weight: 700;
}

/* Estilos para campos opcionales */
.optional-field {
  display: flex;
  font-size: 0.85rem;
  font-weight: 600;
  margin-bottom: 4px;

  align-items: center;
  gap: 0.4rem;
  font-weight: 500;
  color: #6c757d;
}

.optional-icon {
  color: #17a2b8;
  font-size: 0.5rem;
}

.activo {
  color: green;
  font-weight: bold;
}

.status-badge {
  padding: 0.25em 0.5em;
  border-radius: 4px;
  color: white;
}

.status-badge.active {
  background-color: rgb(0, 225, 0);
}

.status-badge.inactive {
  background-color: red;
}

/* DataTable Responsive */
>>>.p-datatable {
  font-size: 0.75rem;
}

>>>.p-datatable .p-datatable-tbody>tr>td {
  padding: 0.4rem;
  word-break: break-word;
  text-align: left;
}

>>>.p-datatable .p-datatable-thead>tr>th {
  padding: 0.35rem 0.4rem;
  font-size: 0.75rem;
}


.p-dialog-mask {
  z-index: 9990 !important;
}

.p-dialog {
  z-index: 9990 !important;
}

/* SweetAlert z-index para que aparezca por encima de los diálogos */
>>>.swal2-container {
  z-index: 99999 !important;
}

>>>.swal2-popup {
  z-index: 99999 !important;
}

/* Tablet Styles */
@media (max-width: 1024px) {
  .responsive-dialog>>>.p-dialog {
    margin: 0.5rem;
    max-height: 95vh;
  }

  >>>.p-datatable {
    font-size: 0.85rem;
  }
}

/* Mobile Styles */
@media (max-width: 768px) {
  .toolbar .p-button .p-button-label {
    display: none;
  }

  .responsive-dialog>>>.p-dialog {
    margin: 0.25rem;
    max-height: 98vh;
  }

  .responsive-dialog>>>.p-dialog-content {
    padding: 0.5rem 0.75rem;
    /* Más compacto en móviles */
  }

  .responsive-dialog>>>.p-dialog-header {
    padding: 0.5rem 1rem;
    /* Reducido padding vertical */
    font-size: 1rem;
  }

  .responsive-dialog>>>.p-dialog-footer {
    padding: 0.4rem 1rem;
    /* Reducido padding vertical */
    justify-content: flex-end;
  }

  .toolbar-container {
    gap: 0.5rem;
  }

  >>>.p-datatable {
    font-size: 0.8rem;
  }

  >>>.p-datatable .p-datatable-tbody>tr>td {
    padding: 0.4rem 0.3rem;
  }

  >>>.p-datatable .p-datatable-thead>tr>th {
    padding: 0.5rem 0.3rem;
    font-size: 0.75rem;
  }

  /* Ajustar botones en móviles */
  >>>.p-button-sm {
    font-size: 0.75rem !important;
    padding: 0.375rem 0.5rem !important;
    min-width: auto !important;
  }

  /* Ajustar botón "Nuevo" para que coincida con otros botones */
  .toolbar>>>.p-button-sm {
    font-size: 0.75rem !important;
    padding: 0.375rem 0.5rem !important;
  }

  /* Reducir altura del input buscador */
  .search-bar .p-inputtext-sm {
    padding: 0.35rem 0.5rem 0.35rem 2.5rem !important;
    font-size: 0.85rem !important;
  }

  /* Ajustar iconos en móviles */
  .required-icon {
    font-size: 0.8rem;
  }

  .optional-icon {
    font-size: 0.6rem;
  }

  >>>.p-inputtext,
  >>>.p-dropdown,
  >>>.p-inputnumber-input {
    font-size: 0.9rem;
    padding: 0.5rem;
  }

  /* Reducir espacios entre campos en móviles */
  .input-container {
    padding-bottom: 20px;
    /* Aumentado para dar espacio al error en móviles */
    margin-bottom: 6px;
  }
}

/* Extra Small Mobile */
@media (max-width: 480px) {
  .toolbar .p-button .p-button-label {
    display: none;
  }

  .responsive-dialog>>>.p-dialog {
    margin: 0.1rem;
    max-height: 99vh;
  }

  .responsive-dialog>>>.p-dialog-content {
    padding: 0.4rem 0.5rem;
    /* Más compacto en móviles extra pequeños */
  }

  .responsive-dialog>>>.p-dialog-header {
    padding: 0.4rem 0.75rem;
    /* Reducido padding vertical */
    font-size: 0.95rem;
  }

  /* Footer mantiene botones alineados a la derecha, no ocupan todo el ancho */
  .responsive-dialog>>>.p-dialog-footer {
    padding: 0.3rem 0.75rem;
    /* Reducido padding vertical */
    justify-content: flex-end;
  }

  .responsive-dialog>>>.p-dialog-footer .p-button {
    width: auto;
    margin-bottom: 0.25rem;
  }

  /* Toolbar mantiene elementos en una línea */
  .toolbar-container {
    gap: 0.4rem;
    flex-wrap: nowrap;
  }

  .toolbar {
    flex-shrink: 0;
    min-width: auto;
  }

  .search-bar {
    flex: 1;
    min-width: 0;
  }

  /* Ajustar botones para que coincidan */
  .toolbar>>>.p-button-sm {
    font-size: 0.75rem !important;
    padding: 0.375rem 0.5rem !important;
  }

  /* Reducir más la altura del input buscador en móviles pequeños */
  .search-bar .p-inputtext-sm {
    padding: 0.3rem 0.5rem 0.3rem 2.5rem !important;
    font-size: 0.8rem !important;
  }

  >>>.p-datatable {
    font-size: 0.75rem;
  }

  >>>.p-datatable .p-datatable-tbody>tr>td {
    padding: 0.3rem 0.2rem;
  }

  >>>.p-datatable .p-datatable-thead>tr>th {
    padding: 0.4rem 0.2rem;
    font-size: 0.7rem;
  }

  /* Iconos más pequeños en móviles extra pequeños */
  .required-icon {
    font-size: 0.7rem;
  }

  .optional-icon {
    font-size: 0.55rem;
  }

  >>>.p-inputtext,
  >>>.p-dropdown,
  >>>.p-inputnumber-input {
    font-size: 0.85rem;
    padding: 0.4rem;
  }

  >>>.p-tag {
    font-size: 0.7rem;
    padding: 0.2rem 0.4rem;
  }

  /* Espacios aún más compactos en móviles extra pequeños */
  .input-container {
    padding-bottom: 20px;
    /* Aumentado para dar espacio al error en móviles pequeños */
    margin-bottom: 4px;
  }
}

/* Paginator Responsive */
@media (max-width: 768px) {
  >>>.p-paginator {
    flex-wrap: wrap !important;
    justify-content: center;
    font-size: 0.85rem;
    padding: 0.5rem;
  }

  >>>.p-paginator .p-paginator-page,
  >>>.p-paginator .p-paginator-next,
  >>>.p-paginator .p-paginator-prev,
  >>>.p-paginator .p-paginator-first,
  >>>.p-paginator .p-paginator-last {
    min-width: 32px !important;
    height: 32px !important;
    font-size: 0.85rem !important;
    padding: 0 6px !important;
    margin: 2px !important;
  }
}

@media (max-width: 480px) {
  >>>.p-paginator {
    font-size: 0.8rem;
    padding: 0.4rem;
  }

  >>>.p-paginator .p-paginator-page,
  >>>.p-paginator .p-paginator-next,
  >>>.p-paginator .p-paginator-prev,
  >>>.p-paginator .p-paginator-first,
  >>>.p-paginator .p-paginator-last {
    min-width: 28px !important;
    height: 28px !important;
    font-size: 0.8rem !important;
    padding: 0 4px !important;
    margin: 1px !important;
  }
}

/* Action Buttons in DataTable */
>>>.p-datatable .p-button {
  margin-right: 0.25rem;
}

@media (max-width: 768px) {
  >>>.p-datatable .p-button {
    margin-right: 0.15rem;
    margin-bottom: 0.15rem;
  }
}

>>>.p-fileupload .p-button.p-fileupload-choose {
  background-color: #22c55e !important;
  border-color: #22c55e !important;
  color: #ffffff !important;
  transition: all 0.2s ease-in-out !important;
}

/* Efecto hover */
>>>.p-fileupload .p-button.p-fileupload-choose:enabled:hover {
  background-color: #16a34a !important;
  border-color: #16a34a !important;
}

/* Efecto focus */
>>>.p-fileupload .p-button.p-fileupload-choose:focus {
  box-shadow: 0 0 0 0.2rem rgba(34, 197, 94, 0.5) !important;
}

/* Efecto active (cuando se hace clic) */
>>>.p-fileupload .p-button.p-fileupload-choose:enabled:active {
  background-color: #15803d !important;
  border-color: #15803d !important;
}

/* Estilo cuando está deshabilitado */
>>>.p-fileupload .p-button.p-fileupload-choose:disabled {
  background-color: #22c55e !important;
  border-color: #22c55e !important;
  opacity: 0.6;
}

>>>.p-fileupload .p-fileupload-buttonbar .p-button.p-component:not(.p-fileupload-choose) {
  background: #ef4444 !important;
  border-color: #ef4444 !important;
  color: #ffffff !important;
  transition: all 0.2s ease-in-out !important;
}

/* Efecto hover */
>>>.p-fileupload .p-fileupload-buttonbar .p-button.p-component:not(.p-fileupload-choose):enabled:hover {
  background: #dc2626 !important;
  border-color: #dc2626 !important;
}

/* Efecto focus */
>>>.p-fileupload .p-fileupload-buttonbar .p-button.p-component:not(.p-fileupload-choose):focus {
  box-shadow: 0 0 0 0.2rem rgba(239, 68, 68, 0.5) !important;
}

/* Efecto active (cuando se hace clic) */
>>>.p-fileupload .p-fileupload-buttonbar .p-button.p-component:not(.p-fileupload-choose):enabled:active {
  background: #b91c1c !important;
  border-color: #b91c1c !important;
}

/* Estilo cuando está deshabilitado */
>>>.p-fileupload .p-fileupload-buttonbar .p-button.p-component:not(.p-fileupload-choose):disabled {
  background: #ef4444 !important;
  border-color: #ef4444 !important;
  opacity: 0.6;
}

>>>.p-fileupload .p-fileupload-files .p-button {
  background: #ef4444 !important;
  border-color: #ef4444 !important;
  color: #ffffff !important;
  transition: all 0.2s ease-in-out !important;
}

/* Efecto hover */
>>>.p-fileupload .p-fileupload-files .p-button:enabled:hover {
  background: #dc2626 !important;
  border-color: #dc2626 !important;
}

/* Efecto focus */
>>>.p-fileupload .p-fileupload-files .p-button:focus {
  box-shadow: 0 0 0 0.2rem rgba(239, 68, 68, 0.5) !important;
}

/* Efecto active (cuando se hace clic) */
>>>.p-fileupload .p-fileupload-files .p-button:enabled:active {
  background: #b91c1c !important;
  border-color: #b91c1c !important;
}

/* Estilo cuando está deshabilitado */
>>>.p-fileupload .p-fileupload-files .p-button:disabled {
  background: #ef4444 !important;
  border-color: #ef4444 !important;
  opacity: 0.6;
}

/* Asegurar que el icono dentro del botón también sea blanco */
>>>.p-fileupload .p-fileupload-files .p-button .p-button-icon {
  color: #ffffff !important;
}

>>>.p-fileupload-row>div:first-child {
  display: none !important;
}

>>>.p-dialog .p-dialog-content {
  padding: 0 1.5rem 1.5rem 1.5rem;
}

/* Estilos del loader */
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
</style>
