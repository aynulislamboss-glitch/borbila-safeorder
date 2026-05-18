( function () {
	'use strict';

	var palette = {
		primary: '#3847ec',
		success: '#16a34a',
		warning: '#f59e0b',
		danger: '#dc2626',
		info: '#0ea5e9',
		gray: '#64748b'
	};

	function numberValue( value ) {
		var number = parseFloat( value || 0 );
		return isNaN( number ) ? 0 : number;
	}

	function hasValues( values ) {
		return ( values || [] ).some( function ( value ) {
			return numberValue( value ) !== 0;
		} );
	}

	function baseOptions() {
		return {
			responsive: true,
			maintainAspectRatio: false,
			plugins: {
				legend: {
					labels: {
						boxWidth: 10,
						color: '#344054',
						font: {
							weight: '700'
						}
					}
				}
			},
			scales: {
				x: {
					grid: {
						display: false
					},
					ticks: {
						color: '#667085'
					}
				},
				y: {
					beginAtZero: true,
					grid: {
						color: '#eef0f4'
					},
					ticks: {
						color: '#667085'
					}
				}
			}
		};
	}

	function reportDataset( chart ) {
		var labels = [];
		var values = [];
		var colors = [ palette.primary, palette.success, palette.warning, palette.danger, palette.info, '#7c3aed', '#0f766e', '#be123c', '#65a30d', '#0891b2' ];

		if ( chart.type === 'product' ) {
			( chart.data || [] ).forEach( function ( row ) {
				labels.push( row.product_name || '' );
				values.push( numberValue( row.net_profit ) );
			} );
		} else if ( chart.type === 'campaign' ) {
			( chart.data || [] ).forEach( function ( row ) {
				labels.push( row.source || '' );
				values.push( numberValue( row.revenue ) );
			} );
		} else {
			( chart.data || [] ).forEach( function ( row ) {
				labels.push( row.label || '' );
				values.push( numberValue( row.count ) );
			} );
		}

		return {
			type: chart.type === 'funnel' ? 'line' : 'bar',
			data: {
				labels: labels,
				datasets: [ {
					label: 'Borbila',
					data: values,
					backgroundColor: colors,
					borderColor: palette.primary,
					borderWidth: chart.type === 'funnel' ? 3 : 0,
					tension: 0.35
				} ]
			},
			options: baseOptions()
		};
	}

	function dashboardConfig( chart ) {
		if ( chart.type === 'revenue_profit' ) {
			return {
				type: 'bar',
				data: {
					labels: chart.labels || [],
					datasets: [
						{
							label: 'Revenue',
							data: chart.revenue || [],
							backgroundColor: 'rgba(56, 71, 236, 0.9)',
							borderRadius: 8,
							maxBarThickness: 28
						},
						{
							label: 'Net Profit',
							data: chart.profit || [],
							backgroundColor: 'rgba(56, 71, 236, 0.22)',
							borderRadius: 8,
							maxBarThickness: 28
						}
					]
				},
				options: baseOptions()
			};
		}

		if ( chart.type === 'delivery_return' ) {
			return {
				type: 'doughnut',
				data: {
					labels: chart.labels || [],
					datasets: [ {
						data: chart.values || [],
						backgroundColor: [ palette.primary, 'rgba(56, 71, 236, 0.18)' ],
						borderColor: '#ffffff',
						borderWidth: 3
					} ]
				},
				options: {
					responsive: true,
					maintainAspectRatio: false,
					cutout: '66%',
					plugins: baseOptions().plugins
				}
			};
		}

		if ( chart.type === 'dashboard_funnel' ) {
			return {
				type: 'bar',
				data: {
					labels: ( chart.data || [] ).map( function ( row ) {
						return row.label || '';
					} ),
					datasets: [ {
						label: 'Count',
						data: ( chart.data || [] ).map( function ( row ) {
							return numberValue( row.count );
						} ),
						backgroundColor: [ 'rgba(56, 71, 236, 0.18)', palette.primary, 'rgba(56, 71, 236, 0.55)', 'rgba(56, 71, 236, 0.34)', 'rgba(56, 71, 236, 0.78)' ],
						borderRadius: 8
					} ]
				},
				options: baseOptions()
			};
		}

		return reportDataset( chart );
	}

	document.addEventListener( 'DOMContentLoaded', function () {
		var charts = window.BSPCharts || {};

		Object.keys( charts ).forEach( function ( id ) {
			var canvas = document.getElementById( id );
			var chart = charts[ id ] || {};
			var config;

			if ( ! canvas || ! window.Chart ) {
				return;
			}

			if ( chart.has_data === false ) {
				return;
			}

			config = dashboardConfig( chart );

			if ( ! config || ! config.data || ! config.data.datasets || ! config.data.datasets.length ) {
				return;
			}

			if ( ! hasValues( config.data.datasets[ 0 ].data ) && chart.type !== 'revenue_profit' ) {
				return;
			}

			if ( chart.type === 'revenue_profit' && ! hasValues( chart.revenue ) && ! hasValues( chart.profit ) ) {
				return;
			}

			new window.Chart( canvas, config );
		} );
	} );
}() );
