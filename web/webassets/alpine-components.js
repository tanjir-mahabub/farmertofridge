// Alpine.js component definitions
document.addEventListener('alpine:init', () => {
    Alpine.data('sidebar', () => ({
        open: false,
        binds: {
            ['@show-sidebar.window']() {
                let _options = this.$event.detail;
                console.log(_options);
                if (_options.id == this.$root.id) {
                    this.open = _options.open;
                } else {
                    this.open = false;
                }
            },
            ['@toggle-sidebar.window']() {
                let _options = this.$event.detail;
                console.log(_options);
                if (_options.id == this.$root.id) {
                    this.open = !this.open;
                } else {
                    this.open = false;
                }
            }
        },
    }));
    Alpine.data('modal', () => ({
      _root: false,
      is_open: false,
      init() {
          this._root = this.$root; //store the absolute root element
      },
      open_modal(_modal_id = "") {
        if (_modal_id != "") { return window.open_modal(_modal_id); }
        this.is_open = true;
        if (modals == 0) {
            let _width = document.body.clientWidth;
            document.body.style.width = _width+"px";
            document.body.classList.add("modal-open");
        }
        console.log("local open modal");
        this._root.style.zIndex = (150+modals).toString();
        if (window.innerWidth >= 640) {
            this._root.children[0].style.maxHeight = "calc(100% - "+(8+modals*2)+"rem)";
        } else {
            this._root.children[0].style.maxHeight = "calc(100% - "+(1+modals)+"rem)";
            this._root.children[0].style.maxWidth = "calc(100% - "+(1+modals)+"rem)";
        }
        modals++;
      },
      close_modal(_modal_id = "") {
        if (_modal_id != "") { return window.close_modal(_modal_id); }
        this.is_open = false;
        
        console.log("local close modal");
        modals=Math.max(0,modals-1);
        if (modals == 0) {
            document.body.classList.remove("modal-open");
            document.body.style.removeProperty("width");
        }
      },
    }));
    Alpine.data('file_input', (_files = [], _max = 2, _accepted_types = "", _allow_existing = false, _volumes = []) => ({ 
        file_fieldname: '',
        files: _files,
        max: _max,
        accepted_types: _accepted_types,
        accepted_types_input: '',
        disabled: false,
        allow_existing: false,
        volumes: _volumes,
        waiting_for_selection: false,
        remove_file(_fileid) {
            console.log("remove file: "+_fileid);
            let _idx = _.findIndex(this.files, {id: _fileid});
            console.log(Alpine.raw(this.files));
            console.log(_idx);
            this.files.splice(_idx,1);
            console.log(Alpine.raw(this.files));
            this.disabled = (this.files.length >= this.max);
        },
        choose_existing() {
            this.$dispatch('open-asset-selector',
                {
                    'accepted_types': [...this.accepted_types],
                    'volumes': [...this.volumes], //list of valid volumes
                    'volume_id': this.volumes[0] ?? '', //default volume to open
                    'items': this.files.filter(x => (x.id != "")).map(x => x.id), //just send IDs
                    'max_items': this.max - _.where(this.files, {id: ""}).length //minus the number of uploaded files from number of selectable files
                }
            );
            this.waiting_for_selection = true;
        },
        binds: {
            ['@asset-selection-complete.window']() {
                if (this.waiting_for_selection) {
                    let _newfiles = this.$event.detail;
                    if (Array.isArray(_newfiles)) {
                        this.files = _newfiles;
                        this.disabled = (this.files.length >= this.max);
                    }
                    this.waiting_for_selection = false;
                }
            }
        },
        init() {
            let _at = "";
            for (let _i = 0; _i < this.accepted_types.length; _i++) {
                let _type = this.accepted_types[_i];
                switch (_type) {
                    case "image": _at += "image/png, image/jpeg, ";
                    break;
                    case "pdf": _at += ".pdf, ";
                    break;
                }
            }
            this.accepted_types_input = _at.substring(0,_at.length-2);

            Sortable.create(this.$root.querySelector(".file_input_list"), {
                animation: 350, 
                dataIdAttr: 'data-id', 
                easing: 'cubic-bezier(0.65, 0, 0.35, 1)',
            });
        }
      }));
    Alpine.data('dynamic_table', (_orderby = '') => ({
        sort_by: true,
        order_by: _orderby,
        tbl_query: "",
        loading: false,
        tbl_qry() {
            this.$nextTick(() => this.$dispatch('table_query'));
        },
        tbl_order(_orderkey) {
            if (this.order_by == _orderkey) { this.sort_by = !this.sort_by; }
            else { this.order_by = _orderkey; this.sort_by = true; }
            this.tbl_qry();
        },
        tbl_clear_qry() {
            this.tbl_query = "";
            this.tbl_qry();
        },
        binds: {
            ['@htmx:before-send.window']() {
                if (this.loading == false) {
                    this.loading = true;
                }
            },
            ['@htmx:after-swap.window']() {
                this.loading = false;
            }
        }
    }))
    
    // Radio input component
    Alpine.data('radioinput', (_options, _selected, _fieldname, _select_first = true) => ({
        roptions: _options, 
        rselected: _selected, 
        fieldname: _fieldname,
        select_first: _select_first,
        init() {
            // Always select the first option by default if select_first is true
            if (this.select_first && this.roptions && this.roptions.length > 0) {
                // Use nextTick to ensure options are populated when using dynamic options
                this.$nextTick(() => {
                    if (!this.rselected) {
                        this.rselected = this.roptions[0].value;
                        // Trigger a change event to ensure any watchers are notified
                        this.$dispatch('rselected-changed', this.rselected);
                    }
                });
            }
            
            // Watch for changes in options to auto-select first option
            this.$watch('roptions', () => {
                if (this.select_first && this.roptions && this.roptions.length > 0 && !this.rselected) {
                    this.rselected = this.roptions[0].value;
                    this.$dispatch('rselected-changed', this.rselected);
                }
            });
        }
    }));

    // Cut selection component
    Alpine.data('cutselection', (_cutType, _cutOptions, _fieldname) => ({
        cutOptionId: null, 
        cutOption: null,
        cutOptions: _cutOptions,
        cutOptionFieldValue: null,
        cutOptionFieldOptions: [],
        cutType: _cutType,
        fieldname: _fieldname,
        showDescription: true,
         getSelectedDescription() {
            if (!this.cutOptionId) return '';
            const option = this.cutOptionFieldOptions.find(o => o.value === this.cutOptionId);
            return option?.description || '';
        },
        
        updatecutOption() {
            //update list of available cut options
            this.cutOptionFieldOptions = this.cutOptions.filter(co => co.portions[this.options.portion]?.enabled ?? false).map(co => {
                let _price = co?.portions[this.options.portion].price;
                if (_price != 0) {
                    _price = _price.toLocaleString(undefined, {minimumFractionDigits: 2});
                }
                return {
                    label: co.name + "<br>" + (_price ? "+ $"+_price : ""),
                    value: co.id,
                    image: co.image,
                    description: co.description
                };
            });

            //check if there are no cut options available at all
            if (this.cutOptionFieldOptions.length == 0) {
                this.cutOption = null;
                this.cutOptionFieldValue = JSON.stringify({
                    type: this.cutType,
                    option: null,
                    price: 0,
                });
                return false;
            }

            // Auto-select first option if no option is selected
            if (!this.cutOptionId && this.cutOptionFieldOptions.length > 0) {
                this.cutOptionId = this.cutOptionFieldOptions[0].value;
            }

            //Get cut option selected
            this.cutOption = _.find(this.cutOptions, {id: this.cutOptionId}) ?? null; 

            //remove if current portion does not support it
            if (this.cutOption && this.cutOption.portions[this.options.portion].enabled == false) {
                this.cutOption = null;
                // Try to select first available option
                if (this.cutOptionFieldOptions.length > 0) {
                    this.cutOptionId = this.cutOptionFieldOptions[0].value;
                    this.cutOption = _.find(this.cutOptions, {id: this.cutOptionId}) ?? null;
                }
            }

            //Update fieldvalue with cut option data
            if (this.cutOption) {
                this.cutOptionFieldValue = JSON.stringify({
                    type: this.cutType,
                    option: this.cutOption.name,
                    price: this.cutOption.portions[this.options.portion].price,
                });
            } else {
                this.cutOptionFieldValue = '';
            }            
        },
        init() {
            // Setup watchers
            this.$watch('cutOptionId', () => this.updatecutOption());
            this.$watch('options.portion', (newValue) => {
                // When portion changes, update options and select first one
                this.updatecutOption();
                
                // If we don't have a valid option selected after portion change,
                // try to select the first available option
                if ((!this.cutOption || !this.cutOptionFieldValue) && this.cutOptionFieldOptions.length > 0) {
                    this.cutOptionId = this.cutOptionFieldOptions[0].value;
                }
            });
            
            this.add_product_selection("&nbsp;&nbsp;" + this.cutType, 
                () => {
                    //get cut option description
                    return (this.cutOption?.name ?? '');
                }, 
                () => { 
                    //get cut option cost
                    let _cost = this.cutOption?.portions[this.options.portion].price;
                    return _cost ?? 0;
                }
            );
            
            // Initial call to setup options
            this.$nextTick(() => {
                if (this.options && this.options.portion) {
                    this.updatecutOption();
                }
            });
        }
    }));
}); 