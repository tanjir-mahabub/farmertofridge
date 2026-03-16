/**
 * Front-End Form
 * https://plugins.doublesecretagency.com/google-maps/address-field/front-end-form/
 *
 * If you are building a front-end form with an Address field,
 * copy & paste this whole file to the front-end of your site.
 * This JavaScript file helps your front-end Address field
 * behave more like a native back-end Address field.
 *
 * Once you have copied this script over to the front-end,
 * you are free to adjust it as necessary to meet the needs
 * of your unique site.
 */

// Create dynamic Address fields on the front-end
window.addressField = window.addressField || {

    // Countries with a comma after the street name
    _commaAfterStreet: [
        'Italy',
    ],

    // Countries where the street number precedes the street name
    _numberFirst: [
        'Australia',
        'Canada',
        'France',
        'Hong Kong',
        'India',
        'Ireland',
        'Malaysia',
        'New Zealand',
        'Pakistan',
        'Singapore',
        'Sri Lanka',
        'Taiwan',
        'Thailand',
        'United Kingdom',
        'United States',
    ],

    // ========================================================================= //

    /*
     * NOTE: Only activate a single subfield!
     * Specify the input ID of the primary subfield.
     *
     *   addressField.activateSubfield('myAddressField-street1')
     */

    // Activate the Google Places Autocomplete on a specified input
    activateSubfield: function (id) {
        
        // Specify which subfield to use for autocompletion
        const subfield = document.getElementById(id+'-street1');

        // Create an Autocomplete object
        const autocomplete = new google.maps.places.Autocomplete(subfield, {
            types: ['geocode'],
            fields: [
                'address_components',
                'formatted_address',
                'geometry.location',
                'name',
                'place_id'
            ]
        });

        // Listen for autocomplete trigger
        autocomplete.addListener('place_changed', () => {

            // Get newly selected place
            let place = autocomplete.getPlace();

            // Get new address info
            let components = place.address_components;
            let coords = place.geometry.location;

            // Set all subfield data
            let address = this._addressComponents(components);
            console.log(address);

            // Helper to populate all input values
            const setInputValues = (address, place, coords) => {
                document.getElementById(id+'-street1').value   = address.street1 || '';
                document.getElementById(id+'-street2').value   = address.street2 || '';
                document.getElementById(id+'-city').value      = address.city    || '';
                document.getElementById(id+'-state').value     = address.state   || '';
                document.getElementById(id+'-zip').value       = address.zip     || '';
                document.getElementById(id+'-country').value   = address.country || '';
                document.getElementById(id+'-placeId').value   = place.placeId   || '';
                document.getElementById(id+'-lat').value       = parseFloat(coords.lat().toFixed(7)) || '';
                document.getElementById(id+'-lng').value       = parseFloat(coords.lng().toFixed(7)) || '';
                document.getElementById(id+'-formatted').value = place.formatted_address || '';
                document.getElementById(id+'-raw').value       = JSON.stringify(place) || '';
            };

            // If postal code is missing, geocode the locality + state to find it
            if (!address.zip) {
                const geocoder = new google.maps.Geocoder();
                const addressQuery = [address.city, address.state, address.country].filter(Boolean).join(', ');
                geocoder.geocode({ address: addressQuery }, (results, status) => {
                    if (status === 'OK' && results && results.length > 0) {
                        for (let result of results) {
                            for (let comp of result.address_components) {
                                if (comp.types.includes('postal_code')) {
                                    address.zip = comp.short_name;
                                    break;
                                }
                            }
                            if (address.zip) break;
                        }
                    }
                    setInputValues(address, place, coords);
                });
            } else {
                setInputValues(address, place, coords);
            }
        });

        // Prevent address selection from attempting to submit the form
        google.maps.event.addDomListener(subfield, 'keydown', (event) => {
            if (event.keyCode === 13) {
                event.preventDefault();
            }
        });

    },

    // ========================================================================= //

    // Format the main street address
    _formatStreetAddress: function (a) {

        // Abbreviate variables
        let streetNumber = a.street_number || '';
        let streetName   = a.route         || '';
        let country      = a.country       || '';

        // Default street format
        let street = `${streetName} ${streetNumber}`;

        // If country with different format, use that format
        if (this._numberFirst.includes(country)) {
            street = `${streetNumber} ${streetName}`;
        } else if (this._commaAfterStreet.includes(country)) {
            street = `${streetName}, ${streetNumber}`;
        }

        // Return formatted street address
        return street.trim().replace(/,*$/,'');
    },

    // Set the formatted address data
    _addressComponents: function (components) {

        // Initialize formatted address data
        let formatted = {};

        // Initialize outgoing data
        let data = {}

        // Loop through address components
        components.forEach(c => {

            // Get component type
            let type = c['types'][0];

            // Format component
            switch (type) {
                case 'locality':
                case 'country':
                case 'administrative_area_level_1':
                    formatted[type] = c['long_name'];
                    break;
                default:
                    formatted[type] = c['short_name'];
                    break;
            }

        });

        // Set address data to Vue
        data.street1 = this._formatStreetAddress(formatted);
        data.street2 = null;
        data.city    = formatted['locality'];
        data.state   = formatted['administrative_area_level_1'];
        data.zip     = formatted['postal_code'];
        data.county  = formatted['county'];
        data.country = formatted['country'];

        // Country-specific adjustments
        switch (formatted['country']) {
            case 'United Kingdom':
                data.city  = formatted['postal_town'];
                data.state = formatted['administrative_area_level_2'];
                break;
        }

        // Send back reformatted data
        return data;
    }

};
