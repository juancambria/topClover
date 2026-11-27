# Clover Orders Integration

A PHP integration module for retrieving and processing order data from the Clover REST API.

## Overview

This project connects to Clover, retrieves order information for a selected date, and transforms payment and transaction details into structured data for reporting and downstream processing.

## Main capabilities

- Retrieve orders for a specific day, including today and yesterday.
- Paginate API requests to process large result sets.
- Retrieve order details, line items, payments, refunds, and employee information.
- Filter out unsuccessful payments and test-mode transactions.
- Normalize payment metadata such as card type, installments, batch number, terminal, and receipt number.
- Map employee identifiers to point-of-sale information.
- Record processing events and errors in application logs.

## Technology

- PHP
- Guzzle HTTP client
- Clover REST API
- MySQLi for point-of-sale reference data

## Configuration

The integration requires Clover API credentials and database connection settings. Configure these through environment-specific variables or a local configuration file that is **not committed to version control**.

Never publish API tokens, database passwords, merchant identifiers, or production endpoints. If credentials have ever been committed to a public repository, revoke and rotate them before using the integration again.

## Project structure

- `src/Clover.php` — API communication, order retrieval, and order-detail processing.
- `src/Informes.php` — reporting-oriented operations and payment normalization.
- `procesa.php` — application entry point.

## Notes

This repository contains integration code. A working deployment also requires valid Clover access, the corresponding reference data source, and environment-specific configuration.
