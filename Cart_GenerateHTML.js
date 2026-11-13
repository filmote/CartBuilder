/* -------------------------------------------------------------------------------

BSD 3-Clause License

Copyright (c) 2019, Filmote and Mr.Blinky
All rights reserved.

Redistribution and use in source and binary forms, with or without
modification, are permitted provided that the following conditions are met:

1. Redistributions of source code must retain the above copyright notice, this
   list of conditions and the following disclaimer.

2. Redistributions in binary form must reproduce the above copyright notice,
   this list of conditions and the following disclaimer in the documentation
   and/or other materials provided with the distribution.

3. Neither the name of the copyright holder nor the names of its
   contributors may be used to endorse or promote products derived from
   this software without specific prior written permission.

THIS SOFTWARE IS PROVIDED BY THE COPYRIGHT HOLDERS AND CONTRIBUTORS "AS IS"
AND ANY EXPRESS OR IMPLIED WARRANTIES, INCLUDING, BUT NOT LIMITED TO, THE
IMPLIED WARRANTIES OF MERCHANTABILITY AND FITNESS FOR A PARTICULAR PURPOSE ARE
DISCLAIMED. IN NO EVENT SHALL THE COPYRIGHT HOLDER OR CONTRIBUTORS BE LIABLE
FOR ANY DIRECT, INDIRECT, INCIDENTAL, SPECIAL, EXEMPLARY, OR CONSEQUENTIAL
DAMAGES (INCLUDING, BUT NOT LIMITED TO, PROCUREMENT OF SUBSTITUTE GOODS OR
SERVICES; LOSS OF USE, DATA, OR PROFITS; OR BUSINESS INTERRUPTION) HOWEVER
CAUSED AND ON ANY THEORY OF LIABILITY, WHETHER IN CONTRACT, STRICT LIABILITY,
OR TORT (INCLUDING NEGLIGENCE OR OTHERWISE) ARISING IN ANY WAY OUT OF THE USE
OF THIS SOFTWARE, EVEN IF ADVISED OF THE POSSIBILITY OF SUCH DAMAGE.

------------------------------------------------------------------------------- */

// V2.56

// First pass:  Render the categories and items used in the selected cart. 

function generateHtmlTable(data) {

    var loader = "";

    if (typeof (data[0]) === 'undefined') {

        return null;

    }

    var html = '<table id=tab class="AltTable"><thead><tr><th valign="top" align="center" style="text-align:center; background-color: #25AAE2; column-width:600px;">';
    html += '<button type="button" id="btnGetData" class="buttonHeader" alt="Download the cart configuration as a CSV file">Download CSV</button><div style="height:2px;"></div>';
    html += '<button type="button" id="btnUploadFile" class="buttonHeader" alt="Upload a previously saved custom cart CSV file">Upload CSV</button><div style="height:2px;"></div>';
    html += '<button type="button" id="btnFlashDevice" class="buttonHeader" alt="Upload a new game">Upload</button><div style="height:2px;"></div>';
//    html += '<div style="height:28px;"></div>';
//    html += '<span class="search"><input type="checkbox" id="rtc" name="rtc" value="0" style="position:relative;left:-5px;width:11px;opacity:0.45"><label for="rtc" style="position:relative;left:-5px;">RTC</label>&nbsp;&nbsp;&nbsp;&nbsp;Boot menu:</span><div style="height:4px;"></div>';
    html += '<span class="search"><input type="checkbox" id="rtc" name="rtc" value="0" style="position:relative;left:-5px;width:11px;opacity:0.45"><label for="rtc" style="position:relative;left:-5px;">RTC</label>&nbsp;&nbsp;&nbsp;&nbsp;Cart Size:</span><div style="height:4px;"></div>';
    html += '<span class="search" id="searchLabel" name="searchLabel">&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;Search Games:</span>';
    html += '</th><th valign="top" style="background-color: #25AAE2; column-width:600px;">';
    html += '<button type="button" id="btnAddCol" class="buttonHeader" alt="Add a new column to the cart">Add Column</button><div style="height:2px;"></div>';
    html += '<button type="button" id="btnGetBin" class="buttonHeader" alt="Download a BIN file for uploading to an Arduboy manually"h>Download BIN</button><div style="height:2px;"></div>';
    html += '<button type="button" id="btnEEPROMMap" class="buttonHeader" alt="Display a heat map of EEPROM use and collisions">EEPROM Map</button><div style="height:2px;"></div>';
    //html += '<select name="loader" id="loader" class="comboBox"><option value="arduboy-fx-loader.png">Arduboy</option><option value="arduboy-mini-loader.png">Arduboy Mini</option><option value="8bitcade_loader.png">8BitCade XL</option><option value="ppot_loader.png">PPOT</option><option value="SSD1306/arduboyloader.png">SSD1306</option><option value="category-screens/Wheezer_Homescreen.png">Wheezer</option></select><div style="height:2px;"></div>';
    html += '<input readonly class="cartSize" id="cartSize" /><div style="height:2px;"></div>';
    html += '<input name="search" id="search" onInput="doSearch()" class="searchBox" onkeydown="return event.key != \'Enter\';"/>';
    html += '</th>';

    catCount = 255;

    $.each(data, function (index, row) {

        // ignore header

        switch (index) {

            case 0:
                break;

            case 1:

                if (row[7] != "") {

                    extraCats = row[7];

                }

                if (row[8] != "") {

                    fullList = row[8];

                }

                loader = row[2];

                break;

            default:

                if (catCount != row[0] && row[0] != 0) {

                    catCount = row[0];
                    html += generateCatHeader(catCount, row[1], row[2], false);


                    // Add category details to global collection..

                    var cat = { name: row[1].trim(), screen: row[2], hex: row[3], data: row[4], save: row[5], version: row [6], developer: row[7], info: row[8] };
                    cats.push(cat);

                }

                break;

        }

    });


    html += '</tr></thead>';
    html += '<tr><td valign="top" style="background-color: #156f96; width: 144px;">';
    html += '<div id="dvCategories" style="text-align:center;"><button type="button" id="btnCreateCategory" class="buttonColumn" style="width: 145px;">Create Category</button></div><br/>';
    html += '</td><td valign="top" style="background-color: #156f96; width: 144px;"><button type="button" id="btnUploadHEXFile" class="buttonColumn" style="width: 145px;">Upload Game</button>';
    // html += 'Search :<input name="search" id="search" onInput="doSearch()" style="width: 130px"/>';
    html += '<ul id="dvUnused" class="sortableColumn" style="margin-top:-5px; margin-bottom: 75px;"></ul></td>';


    catCount = 255;
    var itemIndex = 1;

    $.each(data, function (index, row) {

        //bind header

        if (index == 0) {


        } else {

            if (catCount != row[0] && row[0] != 0) {

                if (catCount != 255 && catCount != 0) {
                    html += '</ul></td>';

                }

                catCount = row[0];
                html += '<td valign="top">';
                html += '<ul id="col' + catCount + '" class="sortableColumn">';

            }
            else {

                if (catCount != 255 && catCount != 0) {

                    html += '<li id="li' + itemIndex + '"><img class="game" onclick="openInfo(' + itemIndex + ');" src="' + row[2] + '" /></li>';
                    itemIndex++;


                    // Add game details to global collection..

                    var url = row[10];
                    var source = row[11];

                    var item = { name: row[1], screen: row[2], hex: row[3], data: row[4], save: row[5], version: row[6], developer: row[7], info: row[8], url: url, source: source, start: row[12], end: row[13], hash: row[14], size: row[15] };
                    items.push(item);

                }

            }

        }

    });

    html += '</ul></td></tr></table>';
    html += '<select hidden name="loader" id="loader" class="comboBox"><option value="arduboy-fx-loader.png">Arduboy</option><option value="arduboy-mini-loader.png">Arduboy Mini</option><option value="8bitcade_loader.png">8BitCade XL</option><option value="ppot_loader.png">PPOT</option><option value="SSD1306/arduboyloader.png">SSD1306</option><option value="category-screens/Wheezer_Homescreen.png">Wheezer</option><option value="arduboy-fxc-loader.png">Arduboy FXC</option></select>';

    $('#csv-display').append(html);

    $("#sortable").sortable();
    $("#sortable").disableSelection();

    $("#dvUnused").sortable({
        connectWith: ".sortableColumn",
        receive: function (event, ui) {
            resizeColumnHeights(true);
        }        
    }).disableSelection();

    $("#dvHidden").sortable();


    for (var i = 1; i <= catCount; i++) {
        var columnName = "#col" + i;
        $(columnName).sortable({
            connectWith: ".sortableColumn",
            receive: function (event, ui) {
                resizeColumnHeights(true);
            },
            update: function(event, ui) {
                suppressOpenInfoDlg = true;
            }
        });

    }

    if (loader != "") {

        $("#loader").val(loader);
    }

    resizeColumnHeights(true);

}


// Second Pass: use the list parameter to fill out unused categories and games not already represented ..

function generateHtmlTable_FullList(data) {

    if (typeof (data[0]) === 'undefined') {

        return null;

    }

    catCount = 255;

    $.each(data, function (index, row) {

        // ignore header

        if (index == 0) { } else {

            if (catCount != row[0] && row[0] != 0) {

                catCount = row[0];


                // Does the cateogries collection already contain this category?

                var pos = cats.map(function (e) {
                    return e.name;
                }).indexOf(row[1]);

                if (pos < 0) {

                    catCount = row[0];
                    $("#dvCategories").append(generateCatImage(row[1], row[2]));

                    // Add category details to global collection..

                    var cat = { name: row[1].trim(), screen: row[2], hex: row[3], data: row[4], save: row[5], version: row [6], developer: row[7], info: row[8] };
                    cats.push(cat);

                }

            }

        }

    });


    catCount = 255;
    var itemIndex = 1;

    $.each(data, function (index, row) {

        if (index == 0) {


        } else {

            if (catCount != row[0] && row[0] != 0) {

                catCount = row[0];

            }
            else {

                if (catCount != 255 && catCount != 0) {


                    // Does the games collection already contain this game ?

                    var pos = items.map(function (e) {
                        return e.hex;
                    }).indexOf(row[3]);

                    if (pos < 0) {

                        var newIndex = items.length + 1;
                        html = '<li id="li' + newIndex + '"><img class="game" onclick="openInfo(' + newIndex + ');" src="' + row[2] + '" /></li>';
                        $('#dvUnused').append(html);


                        // Add game details to global collection..

                        var url = row[10];
                        var source = row[11];

                        var item = { name: row[1], screen: row[2], hex: row[3], data: row[4], save: row[5], version: row[6], developer: row[7], info: row[8], url: url, source: source, start: row[12], end: row[13], hash: row[14], size: row[15] };
                        items.push(item);

                    };

                }

            }

        }

    });

    catCount = catCount;
}


// Generate a category header for use in the table.  Fully contained <td> ..

function generateCatHeader(catCount, catName, imgName, temporaryImage) {

    var html = '';
    html += '<th valign="top">';
    html += '<div id="div' + catName + '" ondrop="drop(event)" ondragover="allowDrop(event)" style="padding-left:5px;">';

    if (temporaryImage) {
        html += '<img class="game" id="catQuestion" draggable="true" ondragstart="drag(event)" src="icons/catQuestion.png" />';
    }
    else {
        html += generateCatImage(catName, imgName);
    }

    html += '</div>';
    html += '<div>&nbsp;&nbsp;<img size=16px src="icons/ArrowLeftMost.png" onclick="moveLeftMost(this.parentNode.parentNode.cellIndex);">';
    html += '&nbsp;<img size=16px src="icons/ArrowLeft.png" onclick="moveLeft(this.parentNode.parentNode.cellIndex);">';
    html += '&nbsp;<img size=16px src="icons/ArrowRight.png" onclick="moveRight(this.parentNode.parentNode.cellIndex);">';
    html += '&nbsp;<img size=16px src="icons/ArrowRightMost.png" onclick="moveRightMost(this.parentNode.parentNode.cellIndex);">';
    html += '&nbsp;&nbsp;&nbsp;<img size=16px src="icons/Delete.png" onclick="deleteColumn(this.parentNode.parentNode,' + catCount + ');">';
    html += '</div></th>';

    return html;

}


// Generate category image only ..

function generateCatImage(catName, imgName) {

    return '<img class="game" id="' + catName + '" draggable="true" ondragstart="drag(event)" src="' + imgName + '" />';

}


function generateExtraCats(data) {

    if (typeof (data[0]) === 'undefined') {

        return null;

    }

    $.each(data, function (index, row) {

        // ignore header

        if (index == 0) { } else {

            if (catCount != row[0] && row[0] != 0) {

                catCount = row[0];


                // Does the cateogries collection already contain this category?

                var pos = cats.map(function (e) {
                    return e.name;
                }).indexOf(row[1]);

                if (pos < 0) {

                    catCount = row[0];
                    $("#dvCategories").append(generateCatImage(row[1], row[2]));

                    // Add category details to global collection..

                    var cat = { name: row[1].trim(), screen: row[2], hex: row[3], data: row[4], save: row[5], version: row [6], developer: row[7], info: row[8] };
                    cats.push(cat);

                }

            }

        }

    });

}
