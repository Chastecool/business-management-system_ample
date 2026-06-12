# Products Import Guide

## Overview
The Products Import feature allows you to bulk import products into your Bar Management System from Excel or CSV files. This is useful for quickly populating your product catalog when setting up the system or migrating from another system.

## File Format Requirements

### Required Columns
Your import file MUST include these columns in the header row:
- **name** - Product name (e.g., "Primus Beer", "Coca-Cola")
- **price** - Product price (numeric value, e.g., 5000)
- **quantity** - Initial stock quantity (numeric value, e.g., 50)

### Optional Columns
These columns are optional and will use defaults if not provided:
- **category** - Product category name (must match existing categories in the system)
- **low_stock_threshold** - Stock level alert threshold (defaults to 5 if not specified)

### Supported File Formats
1. **CSV (.csv)** - Recommended, works out of the box
2. **Excel (.xlsx)** - Supported without additional libraries

## How to Use

### Step 1: Prepare Your File
Create a spreadsheet with your product data. See the example below:

```
name,price,quantity,category,low_stock_threshold
Primus Beer,5000,50,Beer,5
Coca-Cola,2000,100,Soda,10
Nile Pilsner,4500,75,Beer,5
Fanta Orange,1500,80,Soda,10
Heineken,6000,40,Beer,5
Sprite,1500,60,Soda,10
Tusker,4500,55,Beer,5
Soda Water,500,100,Soda,15
```

### Step 2: Download Template (Optional)
Click the "Download CSV template" link in the import modal to get a pre-formatted template file that you can modify.

### Step 3: Import
1. Click the **"Import from Excel"** button on the Products & Stock page
2. Select your prepared CSV or Excel file
3. Click **"Import Products"**
4. The system will validate and import your data

### Step 4: Review Results
After import, you'll see a summary message showing:
- Number of products successfully imported
- Number of rows skipped (if any)
- Details of any errors encountered

## Important Notes

### Category Matching
- If you include a category column, the category names must EXACTLY match existing categories in your system
- Category matching is case-insensitive (e.g., "beer", "Beer", "BEER" all work)
- If a category doesn't match any existing category, the product will be imported without a category assignment
- To manage categories, use the Expenses module (Categories section)

### Validation Rules
- **Product names** cannot be empty
- **Prices** must be non-negative numbers
- **Quantities** must be non-negative whole numbers
- **Low stock thresholds** must be non-negative whole numbers
- Rows that fail validation will be skipped and reported

### Error Handling
- If errors occur during import, you'll receive a warning message listing the problematic rows
- Up to 5 detailed errors are shown; if there are more, you'll see a count of additional errors
- Successfully imported rows are saved even if other rows fail
- You can retry importing a corrected file

## Examples

### Example 1: Minimal CSV (only required fields)
```
name,price,quantity
Product A,1000,10
Product B,2000,20
```

### Example 2: Complete CSV (all fields)
```
name,price,quantity,category,low_stock_threshold
Beer Brand A,5000,50,Beer,5
Soda Brand B,2000,100,Soda,10
Energy Drink C,3000,30,Energy,5
```

### Example 3: Using Excel (.xlsx)
1. Create an Excel spreadsheet with the same column structure
2. Save as `.xlsx` format
3. Upload using the import modal
4. The system will parse and import the data

## Troubleshooting

### "Invalid file format" Error
- Make sure your file has a `.csv`, `.xlsx`, or `.xls` extension
- Check that the file is not corrupted

### "Excel must have columns: name, price, quantity" Error
- Verify your file has these exact column headers (case-insensitive)
- Header names must be in the first row
- Check for extra spaces in header names

### "PhpSpreadsheet library is not installed" Error
- This error should no longer occur for .xlsx imports.
- If you still see this message, ensure your upload is actually an `.xlsx` file and not another format.

### "Category names must match existing categories" Warning
- Verify category names are spelled correctly and match your system categories exactly
- Check if categories need to be created first
- Re-import after creating missing categories

### Some rows were skipped
- Check the error message for specific row numbers and issues
- Verify negative values aren't used for prices, quantities, or thresholds
- Ensure all required fields have values

## Best Practices

1. **Test with a small file first** - Try importing 5-10 products before doing a large batch
2. **Keep original file** - Save your import file for reference and future audits
3. **Verify categories first** - Ensure all categories mentioned in your file exist in the system
4. **Use the template** - Start with the provided template to ensure correct formatting
5. **Check results** - Review the imported products in the Products list to confirm accuracy

## Support

For issues or questions about the import feature, contact your system administrator or refer to the main application documentation.
