<template>
  <main class="main">
    <div class="loading-overlay" v-if="isLoading">
      <div class="loading-container">
        <div class="spinner"></div>
        <div class="loading-text">LOADING...</div>
      </div>
    </div>

    <Toast :breakpoints="{ '920px': { width: '100%', right: '0', left: '0' } }" style="padding-top: 10px;"
      appendTo="body" :baseZIndex="99999"></Toast>

    <Panel>
      <template #header>
        <div class="panel-header">
          <i class="pi pi-bars panel-icon"></i>
          <h4 class="panel-title">SUCURSALES</h4>
        </div>
      </template>

      <div class="toolbar-container">
        <div class="search-bar">
          <span class="p-input-icon-left">
            <i class="pi pi-search" />
            <InputText v-model="buscar" placeholder="Buscar sucursal..." style="width: 100%;" @input="onBuscarInput"
              class="p-inputtext-sm input-full" />
          </span>
        </div>
        <div class="toolbar">
          <Button :label="mostrarLabel ? 'Reset' : ''" icon="pi pi-refresh" @click="resetBusqueda"
            class="p-button-help p-button-sm btn-sm-input" />
          <Button v-if="esSuperAdministrador" :label="mostrarLabel ? 'Nuevo' : ''" icon="pi pi-plus" @click="abrirModal('sucursal', 'registrar')"
            class="p-button-secondary p-button-sm btn-sm-input" />
        </div>
      </div>

      <div>
        <DataTable :value="arraySucursal" responsiveLayout="scroll"
          class="p-datatable-gridlines p-datatable-sm tabla-pro" :rows="5" :responsive="true">

          <Column field="nombre" header="Nombre sucursal"></Column>
          <Column field="nombre_empresa" header="Empresa">
            <template #body="slotProps">
              <div>{{ slotProps.data.nombre_empresa }}</div>
              <small class="p-text-secondary">NIT: {{ slotProps.data.nit_empresa }}</small>
            </template>
          </Column>
          <Column v-if="mostrarLabel" field="codigoSucursal" header="Código sucursal"></Column>

          <!-- columnas que se ocultan en mobile -->
          <Column v-if="mostrarLabel" field="direccion" header="Dirección"></Column>
          <Column v-if="mostrarLabel" field="correo" header="Correo"></Column>
          <Column v-if="mostrarLabel" field="telefono" header="Teléfono"></Column>

          <Column field="departamento" header="Departamento"></Column>
          <Column header="Estado">
            <template #body="slotProps">
              <Tag :severity="Number(slotProps.data.condicion) === 1 ? 'success' : 'danger'"
                :value="Number(slotProps.data.condicion) === 1 ? 'Activo' : 'Desactivado'" class="tag-mini" />
            </template>
          </Column>

          <Column header="Acciones">
            <template #body="slotProps">
              <!-- Administración exclusiva del superadministrador -->
              <Button v-if="esSuperAdministrador" icon="pi pi-pencil" class="p-button-warning btn-mini"
                @click="abrirModal('sucursal', 'actualizar', slotProps.data)" v-tooltip.top="'Editar'" />
              <Button v-if="esSuperAdministrador && Number(slotProps.data.condicion) === 1" icon="pi pi-trash" class="p-button-danger btn-mini"
                @click="desactivarSucursal(slotProps.data.id)" v-tooltip.top="'Desactivar'" />
              <Button v-else-if="esSuperAdministrador" icon="pi pi-check" class="p-button-info btn-mini"
                @click="activarSucursal(slotProps.data.id)" v-tooltip.top="'Activar'" />

              <!-- Botón adicional SOLO visible en móvil -->
              <Button v-if="!mostrarLabel" icon="pi pi-info-circle" class="p-button-help btn-mini"
                @click="mostrarDetalleSucursal(slotProps.data)" />
            </template>
          </Column>
        </DataTable>
        <Paginator :rows="pagination.per_page || 6" :first="Math.max(0, pagination.current_page - 1) * (pagination.per_page || 6)" :totalRecords="pagination.total" @page="onPageChange($event)"></Paginator>
      </div>
    </Panel>

    <Dialog :visible.sync="modal" :modal="true" :closable="false" :draggable="false" :dismissableMask="true"
      :containerStyle="{ width: '95vw', maxWidth: '650px', borderRadius: '14px' }">
      <template #header>
        <div class="dialog-header">
          <i class="pi pi-building dialog-icon"></i>
          <h3>{{ tituloModal }}</h3>
        </div>
      </template>

      <form @submit.prevent="enviarFormulario" class="dialog-body">
        <div class="p-fluid p-formgrid p-grid">
          <div class="p-field p-col-12">
            <label for="idempresa" class="required-field">
              <span class="required-icon">*</span>
              Empresa / NIT
            </label>
            <Dropdown inputId="idempresa" v-model="datosFormulario.idempresa" :options="opcionesEmpresa"
              optionLabel="etiqueta" optionValue="id" placeholder="Seleccione una empresa"
              :class="{ 'p-invalid': errores.idempresa }" @change="cambiarEmpresaFormulario"
              class="dropdown-full" :disabled="!esSuperAdministrador" />
            <small v-if="errores.idempresa" class="p-error">{{ errores.idempresa }}</small>
            <small v-if="cambioEmpresa" class="aviso-multiempresa">
              Se conservarán los puntos de venta existentes. Verifique el código de sucursal y la configuración fiscal del nuevo NIT.
            </small>
          </div>

          <div class="p-field p-col-12 p-md-12">
            <label for="nombre" class="required-field">
              <span class="required-icon">*</span>
              Nombre de la sucursal
            </label>
            <InputText id="nombre" v-model="datosFormulario.nombre" :class="{ 'p-invalid': errores.nombre }"
              @input="validarCampo('nombre')" class="input-full" autocomplete="off" />
            <small v-if="errores.nombre" class="p-error">{{ errores.nombre }}</small>
          </div>

          <div class="p-field p-col-12 p-md-6">
            <label for="departamento" class="required-field">
              <span class="required-icon">*</span>
              Departamento
            </label>
            <Dropdown id="departamento" v-model="datosFormulario.departamento" :options="arrayDepartamentos"
              placeholder="Seleccione" :class="{ 'p-invalid': errores.departamento }"
              @change="validarCampo('departamento')" class="dropdown-full" />
            <small v-if="errores.departamento" class="p-error">{{ errores.departamento }}</small>
          </div>

          <div class="p-field p-col-12 p-md-6">
            <label for="telefono" class="required-field">
              <span class="required-icon">*</span>
              Teléfono
            </label>
            <InputNumber id="telefono" v-model="datosFormulario.telefono" :class="{ 'p-invalid': errores.telefono }"
              @input="validarCampo('telefono')" class="input-number-full" autocomplete="off"/>
            <small v-if="errores.telefono" class="p-error">{{ errores.telefono }}</small>
          </div>

          <div class="p-field p-col-12 p-md-6">
            <label for="direccion" class="required-field">
              <span class="required-icon">*</span>
              Dirección
            </label>
            <InputText id="direccion" v-model="datosFormulario.direccion" :class="{ 'p-invalid': errores.direccion }"
              @input="validarCampo('direccion')" class="input-full" autocomplete="off"/>
            <small v-if="errores.direccion" class="p-error">{{ errores.direccion }}</small>
          </div>

          <div class="p-field p-col-12 p-md-6">
            <label for="correo" class="required-field">
              <span class="required-icon">*</span>
              Correo electrónico
            </label>
            <InputText id="correo" v-model="datosFormulario.correo" :class="{ 'p-invalid': errores.correo }"
              @input="validarCampo('correo')" class="input-full" autocomplete="off"/>
            <small v-if="errores.correo" class="p-error">{{ errores.correo }}</small>
          </div>
        </div>

        <div class="p-fluid p-formgrid p-grid">
          <div class="p-field p-col-12">
            <label for="codigoSucursal" class="required-field">
              <span class="required-icon">*</span>
              Código de sucursal SIAT
            </label>
            <InputNumber inputId="codigoSucursal" v-model="datosFormulario.codigoSucursal" :min="0"
              :useGrouping="false" :maxFractionDigits="0" :class="{ 'p-invalid': errores.codigoSucursal }"
              :disabled="!datosFormulario.idempresa || (tipoAccion === 2 && !cambioEmpresa)"
              @input="validarCampo('codigoSucursal')" class="input-number-full" />
            <small v-if="errores.codigoSucursal" class="p-error">{{ errores.codigoSucursal }}</small>
            <small v-if="tipoAccion === 1 || cambioEmpresa" class="aviso-multiempresa">
              Ingrese el código habilitado para el NIT seleccionado. No se asigna un código automáticamente.
            </small>
          </div>
        </div>
      </form>

      <template #footer>
        <div class="dialog-footer">
          <Button label="Cerrar" icon="pi pi-times" class="p-button-danger btn-sm" @click="cerrarModal" />
          <Button v-if="tipoAccion === 1" label="Guardar" icon="pi pi-check" class="p-button-success btn-sm"
            @click="enviarFormulario" autofocus />
          <Button v-if="tipoAccion === 2" label="Actualizar" icon="pi pi-check" class="p-button-warning btn-sm"
            @click="enviarFormulario" autofocus />
        </div>
      </template>
    </Dialog>


    <Dialog :visible.sync="dialogDetalle" header="Detalles de la Sucursal" :modal="true" :closable="false"
      :draggable="false" :dismissableMask="true"
      :containerStyle="{ width: '90vw', maxWidth: '420px', borderRadius: '12px' }">
      <div class="dialog-detalle">
        <div class="detalle-item">
          <i class="pi pi-building icono"></i>
          <div>
            <label>Empresa / NIT</label>
            <p>{{ sucursalSeleccionada.nombre_empresa || '—' }} ({{ sucursalSeleccionada.nit_empresa || '—' }})</p>
          </div>
        </div>
        <div class="detalle-item">
          <i class="pi pi-map-marker icono"></i>
          <div>
            <label>Dirección</label>
            <p>{{ sucursalSeleccionada.direccion || '—' }}</p>
          </div>
        </div>

        <div class="detalle-item">
          <i class="pi pi-envelope icono"></i>
          <div>
            <label>Correo</label>
            <p>{{ sucursalSeleccionada.correo || '—' }}</p>
          </div>
        </div>

        <div class="detalle-item">
          <i class="pi pi-phone icono"></i>
          <div>
            <label>Teléfono</label>
            <p>{{ sucursalSeleccionada.telefono || '—' }}</p>
          </div>
        </div>
      </div>

      <template #footer>
        <Button label="Cerrar" icon="pi pi-times" class="p-button-danger p-button-sm" @click="dialogDetalle = false" />
      </template>
    </Dialog>
  </main>
</template>

<script>
import { esquemaSucursal } from "../constants/validations";
import Breadcrumb from "primevue/breadcrumb";
import Panel from "primevue/panel";
import Button from "primevue/button";
import InputText from "primevue/inputtext";
import Dropdown from "primevue/dropdown";
import DataTable from "primevue/datatable";
import Column from "primevue/column";
import Dialog from "primevue/dialog";
import Paginator from "primevue/paginator";
import Tag from "primevue/tag";
import InputNumber from "primevue/inputnumber";
import Tooltip from 'primevue/tooltip';
import ToastService from 'primevue/toastservice';
import Toast from 'primevue/toast';

export default {
  components: {
    Breadcrumb,
    Panel,
    Button,
    InputText,
    Dropdown,
    DataTable,
    Column,
    Dialog,
    Paginator,
    Tag,
    InputNumber,
    Toast,
    ToastService
  },
  directives: {
    'tooltip': Tooltip
  },
  data() {
    return {
      dialogDetalle: false,
      sucursalSeleccionada: {},
      mostrarLabel: true,
      isLoading: false,
      // criterioOptions eliminado
      esSuperAdministrador: false,
      empresaOriginal: null,
      codigoSucursalOriginal: null,
      datosFormulario: {
        idempresa: null,
        codigoSucursal: null,
        nombre: "",
        direccion: "",
        correo: "",
        telefono: "",
        departamento: "",
      },
      errores: {},

      arraySucursal: [],
      arrayDepartamentos: [
        "Beni",
        "Chuquisaca",
        "Cochabamba",
        "La Paz",
        "Oruro",
        "Pando",
        "Potosí",
        "Santa Cruz",
        "Tarija",
      ],
      modal: 0,
      tituloModal: "",
      tipoAccion: 0,
      pagination: {
        total: 0,
        current_page: 0,
        per_page: 0,
        last_page: 0,
        from: 0,
        to: 0,
      },
      offset: 3,
      // criterio eliminado
      searchTimeout: null,
      arrayEmpresa: [],
      buscar: "",
    };
  },
  computed: {
    opcionesEmpresa() {
      return this.arrayEmpresa.map((empresa) => ({
        id: Number(empresa.id),
        etiqueta: empresa.nombre + " | NIT: " + empresa.nit,
      }));
    },
    cambioEmpresa() {
      return this.tipoAccion === 2 && this.datosFormulario.idempresa !== null &&
        Number(this.datosFormulario.idempresa) !== Number(this.empresaOriginal);
    },
    isActived: function () {
      return this.pagination.current_page;
    },
    pagesNumber: function () {
      if (!this.pagination.to) {
        return [];
      }

      var from = this.pagination.current_page - this.offset;
      if (from < 1) {
        from = 1;
      }

      var to = from + this.offset * 2;
      if (to >= this.pagination.last_page) {
        to = this.pagination.last_page;
      }

      var pagesArray = [];
      while (from <= to) {
        pagesArray.push(from);
        from++;
      }
      return pagesArray;
    },
  },

  methods: {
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
    mostrarDetalleSucursal(data) {
      this.sucursalSeleccionada = data;
      this.dialogDetalle = true;
    },
    resetBusqueda() {
      this.buscar = "";
      this.listarSucursal(1, this.buscar);
      this.toastInfo("Búsqueda reiniciada");
    },
    handleResize() {
      this.mostrarLabel = window.innerWidth > 768; // cambia según breakpoint deseado
    },
    errorCampoMultiempresa(campo) {
      if (campo === "idempresa") {
        const id = Number(this.datosFormulario.idempresa);
        if (!this.opcionesEmpresa.some((empresa) => empresa.id === id)) {
          return "Seleccione una empresa válida.";
        }
        return null;
      }

      const codigo = this.datosFormulario.codigoSucursal;
      if (codigo === null || codigo === "" || codigo === undefined ||
          !Number.isInteger(Number(codigo)) || Number(codigo) < 0) {
        return "Ingrese un código de sucursal entero y mayor o igual a cero.";
      }
      return null;
    },
    cambiarEmpresaFormulario() {
      this.datosFormulario.codigoSucursal = this.tipoAccion === 2 && !this.cambioEmpresa
        ? this.codigoSucursalOriginal : null;
      this.$set(this.errores, "idempresa", this.errorCampoMultiempresa("idempresa"));
      this.$set(this.errores, "codigoSucursal", null);
    },
    async validarCampo(campo) {
      if (campo === "idempresa" || campo === "codigoSucursal") {
        this.$set(this.errores, campo, this.errorCampoMultiempresa(campo));
        return;
      }
      try {
        await esquemaSucursal.validateAt(campo, this.datosFormulario);
        this.$set(this.errores, campo, null);
      } catch (error) {
        this.$set(this.errores, campo, error.message);
      }
    },
    async enviarFormulario() {
      if (!this.esSuperAdministrador || this.isLoading) return;

      const erroresValidacion = {};
      try {
        await esquemaSucursal.validate(this.datosFormulario, { abortEarly: false });
      } catch (error) {
        const errores = error.inner && error.inner.length ? error.inner : [error];
        if (!errores.some((e) => e.path)) {
          this.toastError("No se pudieron validar los datos de la sucursal.");
          return;
        }
        errores.forEach((e) => {
          if (e.path) erroresValidacion[e.path] = e.message;
        });
      }

      ["idempresa", "codigoSucursal"].forEach((campo) => {
        const mensaje = this.errorCampoMultiempresa(campo);
        if (mensaje) erroresValidacion[campo] = mensaje;
      });
      this.errores = erroresValidacion;
      if (Object.keys(erroresValidacion).length) return;

      if (this.tipoAccion === 2 && this.cambioEmpresa) {
        const resultado = await swal({
          title: "¿Cambiar la empresa de esta sucursal?",
          text: "Los puntos de venta y los almacenes conservarán su asociación. Las nuevas ventas utilizarán la empresa seleccionada, según la lógica de facturación del sistema. Confirme que el código fiscal sea correcto.",
          type: "warning",
          showCancelButton: true,
          confirmButtonText: "Continuar",
          cancelButtonText: "Cancelar",
        });
        if (!resultado.value) return;
      }

      if (this.tipoAccion === 2) {
        await this.actualizarSucursal(this.datosFormulario);
      } else if (this.tipoAccion === 1) {
        await this.registrarSucursal(this.datosFormulario);
      }
    },
    mostrarErrorGuardado(error, mensajeAlternativo) {
      const datos = error.response && error.response.data;
      if (datos && datos.errors) {
        Object.keys(datos.errors).forEach((campo) => {
          const valor = datos.errors[campo];
          this.$set(this.errores, campo, Array.isArray(valor) ? valor[0] : valor);
        });
      }
      // Nunca mostrar detalles internos de excepciones del servidor.
      const estado = error.response && error.response.status;
      if (datos && datos.errors && estado === 422) {
        const campos = Object.keys(datos.errors);
        const primerError = campos.length > 0 ? datos.errors[campos[0]] : null;
        this.toastError((Array.isArray(primerError) ? primerError[0] : primerError) || mensajeAlternativo);
      } else {
        this.toastError(estado === 403 ? "No tiene permiso para administrar sucursales." : mensajeAlternativo);
      }
    },

    async listarSucursal(page, buscar) {
      let me = this;
      try {
        this.isLoading = true; // Activar loading
        const response = await axios.get("/sucursal", { params: { page, buscar } });
        const respuesta = response.data;
        me.arraySucursal = respuesta.sucursales.data;
        me.pagination = respuesta.pagination;
        me.arrayEmpresa = respuesta.empresas || [];
        me.esSuperAdministrador = respuesta.esSuperAdministrador === true;
      } catch (error) {
        console.error("Error al listar sucursales:", error);
        me.toastError("No se pudieron cargar las sucursales");
      } finally {
        setTimeout(() => {
          this.isLoading = false; // Desactivar loading
        }, 500);
      }
    },
    onBuscarInput() {
      if (this.searchTimeout) {
        clearTimeout(this.searchTimeout);
      }
      this.searchTimeout = setTimeout(() => {
        this.listarSucursal(1, this.buscar);
      }, 300);
    },
    cambiarPagina(page, buscar) {
      let me = this;
      me.pagination.current_page = page;
      me.listarSucursal(page, buscar);
    },

    onPageChange(event) {
      this.listarSucursal(event.page + 1, this.buscar);
    },

    async registrarSucursal(datos) {
      try {
        this.isLoading = true; // Activar loading
        await axios.post("/sucursal/registrar", datos);
        this.toastSuccess("Sucursal Registrada");
        this.cerrarModal();
        await this.listarSucursal(1, this.buscar);
      } catch (error) {
        console.error("Error al registrar sucursal:", error.response && error.response.status);
        this.mostrarErrorGuardado(error, "No se pudo registrar la sucursal");
      } finally {
        this.isLoading = false; // Desactivar loading
      }
    },

    async actualizarSucursal(datos) {
      try {
        this.isLoading = true; // Activar loading
        await axios.put("/sucursal/actualizar", datos);
        this.toastSuccess("Sucursal actualizada correctamente");

        this.cerrarModal();
        await this.listarSucursal(1, this.buscar);
      } catch (error) {
        console.error("Error al actualizar sucursal:", error.response && error.response.status);
        this.mostrarErrorGuardado(error, "No se pudo actualizar la sucursal");
      } finally {
        this.isLoading = false; // Desactivar loading
      }
    },
    async desactivarSucursal(id) {
      try {
        const result = await swal({
          title: "Esta seguro de desactivar esta sucursal?",
          type: "warning",
          showCancelButton: true,
          confirmButtonColor: "#3085d6",
          cancelButtonColor: "#d33",
          confirmButtonText: "Aceptar!",
          cancelButtonText: "Cancelar",
          confirmButtonClass: "btn btn-success",
          cancelButtonClass: "btn btn-danger",
          buttonsStyling: false,
          reverseButtons: true,
        });

        if (result.value) {
          this.isLoading = true; // Activar loading
          await axios.put("/sucursal/desactivar", { id: id });
          await this.listarSucursal(1, this.buscar);;

          this.toastSuccess("Sucursal desactivada correctamente");
        }
      } catch (error) {
        console.error("Error al desactivar:", error);
        this.toastError("No se pudo desactivar la sucursal");
      } finally {
        this.isLoading = false; // Desactivar loading
      }
    },
    async activarSucursal(id) {
      try {
        const result = await swal({
          title: "Esta seguro de activar esta sucursal?",
          type: "warning",
          showCancelButton: true,
          confirmButtonColor: "#3085d6",
          cancelButtonColor: "#d33",
          confirmButtonText: "Aceptar!",
          cancelButtonText: "Cancelar",
          confirmButtonClass: "btn btn-success",
          cancelButtonClass: "btn btn-danger",
          buttonsStyling: false,
          reverseButtons: true,
        });

        if (result.value) {
          this.isLoading = true; // Activar loading
          await axios.put("/sucursal/activar", { id: id });
          await this.listarSucursal(1, this.buscar);;

          this.toastSuccess("Activacion exitosa");
        }
      } catch (error) {
        console.error("Error al activar:", error);
        this.toastError("No se pudo activar la sucursal");
      } finally {
        this.isLoading = false; // Desactivar loading
      }
    },
    cerrarModal() {
      this.modal = 0;
      this.tituloModal = "";
      this.errores = {};
    },
    abrirModal(modelo, accion, data = []) {
      if (!this.esSuperAdministrador) return;
      this.errores = {};
      switch (modelo) {
        case "sucursal": {
          switch (accion) {
            case "registrar": {
              this.modal = 1;
              this.tituloModal = "REGISTRAR SUCURSAL";
              this.empresaOriginal = null;
              this.codigoSucursalOriginal = null;
              (this.datosFormulario = {
                idempresa: null,
                codigoSucursal: null,
                nombre: "",
                direccion: "",
                correo: "",
                telefono: "",
                departamento: "",
              }),
                (this.tipoAccion = 1);
              break;
            }
            case "actualizar": {
              this.modal = 1;
              this.tituloModal = "ACTUALIZAR SUCURSAL";
              this.tipoAccion = 2;
              this.empresaOriginal = Number(data["idempresa"]);
              this.codigoSucursalOriginal = Number(data["codigoSucursal"]);
              this.datosFormulario = {
                id: data["id"],
                idempresa: this.empresaOriginal,
                nombre: data["nombre"],
                direccion: data["direccion"],
                correo: data["correo"],
                telefono: data["telefono"],
                departamento: data["departamento"],
                codigoSucursal: this.codigoSucursalOriginal,
              };
              break;
            }
          }
        }
      }
    },
  },
  async mounted() {
    this.handleResize();
    window.addEventListener("resize", this.handleResize);
    try {
      this.isLoading = true; // Activar loading
      await this.listarSucursal(1, this.buscar);
    } catch (error) {
      console.error("Error en la carga inicial:", error);
      this.toastError("Error al cargar los datos iniciales");
    } finally {
      setTimeout(() => {
        this.isLoading = false; // Desactivar loading
      }, 500);
    }
  },

  beforeDestroy() {
    window.removeEventListener("resize", this.handleResize);
    if (this.searchTimeout) clearTimeout(this.searchTimeout);
  },
};
</script>

<style scoped>
.aviso-multiempresa {
  display: block;
  margin-top: 5px;
  color: #6b7280;
  font-size: 0.82rem;
}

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

/* Estilos para campos opcionales */
.optional-field {
  display: flex;
  font-size: 0.85rem;
  font-weight: 600;
  margin-bottom: 4px;
  gap: 0.4rem;
  font-weight: 500;
  color: #6c757d;
}

.optional-icon {
  color: #17a2b8;
  font-size: 0.7rem;
}

/* Estilo uniforme para Dropdown (igual que InputText) */
.dropdown-full {
  width: 100% !important;
  font-size: 0.8rem;
  border-radius: 6px;
  box-sizing: border-box;
}

/* Input dentro del dropdown */
.dropdown-full>>>.p-dropdown-label {
  padding: 6px 8px !important;
  font-size: 0.8rem;
}

/* Flecha del dropdown */
.dropdown-full>>>.p-dropdown-trigger {
  width: 2rem !important;
}

/* Borde al focus */
.dropdown-full>>>.p-dropdown {
  border: 1px solid #ccc;
  transition: border 0.2s;
}

.dropdown-full>>>.p-dropdown.p-focus {
  border-color: #0ea5e9;
  box-shadow: 0 0 0 0.15rem rgba(14, 165, 233, 0.25);
}

/* 🔹 Opciones del panel (lista desplegable) */
.dropdown-full>>>.p-dropdown-panel .p-dropdown-item {
  font-size: 0.8rem !important;
  padding: 6px 10px !important;
  min-height: auto !important;
  /* evita que queden muy grandes */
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

/* 🔹 Estilo especial para InputNumber */
.input-number-full {
  width: 100%;
}

.input-number-full>>>.p-inputtext {
  width: 100% !important;
  font-size: 0.8rem;
  padding: 6px 8px;
  box-sizing: border-box;
}

.tabla-pro {
  width: 100%;
  white-space: nowrap;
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

.tabla-pro img {
  border-radius: 4px;
  object-fit: contain;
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

.dialog-header {
  display: flex;
  align-items: center;
  gap: 0.75rem;
  padding-bottom: 0.5rem;
  border-bottom: 1px solid #e5e7eb;
}

.dialog-header h3 {
  font-weight: 600;
  color: #1f2937;
  font-size: 1.25rem;
  margin: 0;
}

.dialog-icon {
  font-size: 1.5rem;
  color: #3b82f6;
}

.dialog-body label {
  font-weight: 600;
  color: #374151;
  font-size: 0.85rem;
}

.dialog-body .required {
  color: #ef4444;
  font-weight: bold;
}

.codigo-sucursal {
  margin-top: 1rem;
  background: #f3f4f6;
  padding: 0.75rem;
  border-radius: 8px;
  font-size: 0.9rem;
  display: flex;
  align-items: center;
  gap: 0.5rem;
  color: #374151;
}

.codigo-sucursal i {
  color: #3b82f6;
  font-size: 1.1rem;
}

.dialog-footer {
  display: flex;
  justify-content: flex-end;
  gap: 0.5rem;
}

.dialog-detalle {
  display: flex;
  flex-direction: column;
  gap: 1rem;
  padding: 0.5rem 0;
}

.detalle-item {
  display: flex;
  align-items: flex-start;
  gap: 0.75rem;
  background: #f9fafb;
  border: 1px solid #e5e7eb;
  border-radius: 10px;
  padding: 0.75rem;
  transition: box-shadow 0.2s ease;
}

.detalle-item:hover {
  box-shadow: 0 2px 6px rgba(0, 0, 0, 0.05);
}

.detalle-item label {
  font-weight: 600;
  color: #374151;
  font-size: 0.85rem;
}

.detalle-item p {
  margin: 0.1rem 0 0 0;
  color: #4b5563;
  font-size: 0.9rem;
  word-break: break-word;
}

.icono {
  font-size: 1.4rem;
  color: #3b82f6;
  margin-top: 0.1rem;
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

.modal-footer-buttons {
  padding-top: 1rem;
}
</style>
